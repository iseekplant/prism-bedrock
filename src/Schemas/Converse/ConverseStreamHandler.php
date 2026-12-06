<?php

namespace Prism\Bedrock\Schemas\Converse;

use Aws\Api\Parser\DecodingEventStreamIterator;
use Aws\Api\Parser\NonSeekableStreamDecodingEventStreamIterator;
use Generator;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Prism\Bedrock\Bedrock;
use Prism\Bedrock\Exceptions\PrismBedrockException;
use Prism\Bedrock\Schemas\Converse\Concerns\BuildsToolResultMessage;
use Prism\Bedrock\Schemas\Converse\Maps\CitationsMapper;
use Prism\Bedrock\Schemas\Converse\Maps\FinishReasonMap;
use Prism\Bedrock\Streaming\Events\HeartbeatEvent;
use Prism\Bedrock\ValueObjects\ConverseStreamState;
use Prism\Prism\Concerns\CallsTools;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismRateLimitedException;
use Prism\Prism\Streaming\EventID;
use Prism\Prism\Streaming\Events\CitationEvent;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\StepFinishEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\StreamStartEvent;
use Prism\Prism\Streaming\Events\TextCompleteEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Streaming\Events\TextStartEvent;
use Prism\Prism\Streaming\Events\ThinkingCompleteEvent;
use Prism\Prism\Streaming\Events\ThinkingEvent;
use Prism\Prism\Streaming\Events\ThinkingStartEvent;
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\Streaming\Events\ToolResultEvent;
use Prism\Prism\Text\Request;
use Prism\Prism\ValueObjects\MessagePartWithCitations;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolError;
use Prism\Prism\ValueObjects\ToolResult;
use Prism\Prism\ValueObjects\Usage;
use Throwable;

class ConverseStreamHandler
{
    use BuildsToolResultMessage, CallsTools;

    protected Response $httpResponse;

    protected ConverseStreamState $state;

    /**
     * Raw (unparseable) inputs of tool calls in the current step, keyed by tool call id.
     *
     * @var array<string, string>
     */
    protected array $invalidToolCalls = [];

    /**
     * Number of consecutive steps in which every tool call was invalid or unknown.
     */
    protected int $sequentialToolErrors = 0;

    public function __construct(protected PendingRequest $client)
    {
        $this->state = new ConverseStreamState();
    }

    /**
     * @return Generator<StreamEvent>
     */
    public function handle(Request $request): Generator
    {
        $this->sequentialToolErrors = 0;

        yield from $this->streamRequest($request);
    }

    /**
     * @return Generator<StreamEvent>
     */
    public function streamRequest(Request $request, int $depth = 0, int $attempts = 0): Generator
    {
        try {
            $attempts++;
            $response = $this->sendRequest($request);
            yield from $this->processStream($response, $request, $depth);
        } catch (PrismBedrockException $e) {
            $retryable = $e->isRetryable && $attempts < 3;

            yield new ErrorEvent(
                id: EventID::generate(),
                timestamp: time(),
                errorType: 'retryable_stream_exception',
                message: $e->getMessage(),
                recoverable: $retryable,
                metadata: ['attempt' => $attempts],
            );

            if ($retryable) {
                yield from $this->streamRequest($request, $depth, $attempts);
            } else {
                throw $e->retryable(false);
            }
        }
    }

    /**
     * @return array<string,mixed>
     */
    public static function buildPayload(Request $request, int $stepCount = 0): array
    {
        return ConverseTextHandler::buildPayload(
            $request,
            $stepCount
        );
    }

    protected function sendRequest(Request $request): Response
    {
        return $this->client
            ->withOptions(['stream' => true])
            ->post(
                'converse-stream',
                static::buildPayload($request)
            );
    }

    /**
     * @return Generator<StreamEvent>
     */
    protected function processStream(Response $response, Request $request, int $depth = 0): Generator
    {
        $this->state->reset();
        $this->invalidToolCalls = [];

        $this->state
            ->withModel($request->model());

        $stream = $response->getBody();

        if ($stream->isSeekable()) {
            $decoder = new DecodingEventStreamIterator($stream);
        } else {
            $decoder = new NonSeekableStreamDecodingEventStreamIterator($stream);
        }

        foreach ($decoder as $message) {
            yield new HeartbeatEvent(
                id: EventID::generate(),
                timestamp: time(),
            );

            $streamEvent = $this->processMessage($message);

            if ($streamEvent instanceof Generator) {
                yield from $streamEvent;
            } elseif ($streamEvent instanceof StreamEvent) {
                yield $streamEvent;
            }
        }

        if ($this->state->hasToolCalls()) {
            yield from $this->handleToolCalls($request, $this->mapToolCalls(), $depth);

            return;
        }

        $this->state->markStepFinished();
        yield new StepFinishEvent(
            id: EventID::generate(),
            timestamp: time()
        );
    }

    /**
     * @param  array<int, ToolCall>  $toolCalls
     * @return Generator<StreamEvent>
     */
    protected function handleToolCalls(Request $request, array $toolCalls, int $depth): Generator
    {
        $toolResults = [];
        $erroredToolCalls = 0;

        foreach ($toolCalls as $toolCall) {
            if (array_key_exists($toolCall->id, $this->invalidToolCalls)) {
                $toolResult = new ToolResult(
                    toolCallId: $toolCall->id,
                    toolName: $toolCall->name,
                    args: [],
                    result: $this->invalidToolCallMessage($toolCall),
                );

                $toolResults[] = $toolResult;

                yield new ToolResultEvent(
                    id: EventID::generate(),
                    timestamp: time(),
                    toolResult: $toolResult,
                    messageId: $this->state->messageId(),
                    success: false,
                    error: $toolResult->result,
                );

                $erroredToolCalls++;

                continue;
            }

            try {
                $tool = $this->resolveTool($toolCall->name, $request->tools());
            } catch (PrismException $e) {
                $message = sprintf(
                    'Error: the tool "%s" does not exist. Only call tools that are listed as available, using their exact names.',
                    $toolCall->name,
                );

                $toolResult = new ToolResult(
                    toolCallId: $toolCall->id,
                    toolName: $toolCall->name,
                    args: $toolCall->arguments(),
                    result: $message,
                );

                $toolResults[] = $toolResult;

                yield new ToolResultEvent(
                    id: EventID::generate(),
                    timestamp: time(),
                    toolResult: $toolResult,
                    messageId: $this->state->messageId(),
                    success: false,
                    error: $message,
                );

                $erroredToolCalls++;

                continue;
            }

            try {
                $success = true;
                $error = null;

                $args = $toolCall->arguments();

                $result = call_user_func_array(
                    $tool->handle(...),
                    $args
                );

                if ($result instanceof ToolError) {
                    $result = $result->message;
                    $success = false;
                    $error = $result;
                }

                $toolResult = new ToolResult(
                    toolCallId: $toolCall->id,
                    toolName: $toolCall->name,
                    args: $args,
                    result: $result,
                );

                $toolResults[] = $toolResult;

                yield new ToolResultEvent(
                    id: EventID::generate(),
                    timestamp: time(),
                    toolResult: $toolResult,
                    messageId: $this->state->messageId(),
                    success: $success,
                    error: $error,
                );
            } catch (Throwable $e) {
                $errorResultObj = new ToolResult(
                    toolCallId: $toolCall->id,
                    toolName: $toolCall->name,
                    args: $toolCall->arguments(),
                    result: []
                );

                yield new ToolResultEvent(
                    id: EventID::generate(),
                    timestamp: time(),
                    toolResult: $errorResultObj,
                    messageId: $this->state->messageId(),
                    success: false,
                    error: $e->getMessage()
                );
            }
        }

        if ($toolResults !== []) {
            $this->state->markStepFinished();
            yield new StepFinishEvent(
                id: EventID::generate(),
                timestamp: time()
            );
            $thinkingAdditionalContent = array_filter([
                'thinking' => $this->state->currentThinking() !== '' ? $this->state->currentThinking() : null,
                'thinking_signature' => $this->state->currentThinkingSignature() !== '' ? $this->state->currentThinkingSignature() : null,
            ], fn ($value): bool => $value !== null);

            $request->addMessage(new AssistantMessage(
                content: $this->state->currentText(),
                toolCalls: $toolCalls,
                additionalContent: $thinkingAdditionalContent,
            ));

            $request->addMessage($this->toolResultMessage($request, $toolResults, $depth + 1));

            $this->sequentialToolErrors = $erroredToolCalls === count($toolCalls)
                ? $this->sequentialToolErrors + 1
                : 0;

            $maxSequentialToolErrors = $this->maxSequentialToolErrors($request);

            if ($this->sequentialToolErrors >= $maxSequentialToolErrors) {
                yield new ErrorEvent(
                    id: EventID::generate(),
                    timestamp: time(),
                    errorType: 'too_many_tool_errors',
                    message: sprintf(
                        'Stopped after %d sequential steps where every tool call was invalid or referenced an unknown tool.',
                        $this->sequentialToolErrors,
                    ),
                    recoverable: false,
                    metadata: ['sequential_tool_errors' => $this->sequentialToolErrors],
                );

                return;
            }

            // Continue streaming if within step limit
            $depth++;
            if ($depth < $request->maxSteps()) {
                yield from $this->streamRequest($request, $depth);
            }
        }
    }

    protected function maxSequentialToolErrors(Request $request): int
    {
        return max(1, (int) ($request->providerOptions('maxSequentialToolErrors') ?? 3));
    }

    protected function shouldContinue(Request $request, int $depth): bool
    {
        return $depth < $request->maxSteps();
    }

    /**
     * @return array<int, ToolCall>
     */
    protected function mapToolCalls(): array
    {
        return array_values(array_map(function (array $toolCall): ToolCall {
            $input = $this->parseToolInput(data_get($toolCall, 'id'), data_get($toolCall, 'input'));

            return new ToolCall(
                id: data_get($toolCall, 'id'),
                name: data_get($toolCall, 'name'),
                arguments: $input
            );
        }, $this->state->toolCalls()));
    }

    /**
     * Decode streamed tool input. Input that cannot be decoded into an object (typically
     * because the model hit its token limit mid tool call) is recorded as invalid so the
     * tool is not executed and the model is told what went wrong.
     *
     * @return array<string, mixed>
     */
    protected function parseToolInput(string $id, mixed $input): array
    {
        if (! is_string($input) || trim($input) === '') {
            return is_array($input) ? $input : [];
        }

        $decoded = json_validate($input) ? json_decode($input, true) : null;

        if (! is_array($decoded)) {
            $this->invalidToolCalls[$id] = $input;

            return [];
        }

        return $decoded;
    }

    protected function invalidToolCallMessage(ToolCall $toolCall): string
    {
        $truncated = $this->state->finishReason() === FinishReason::Length;

        return sprintf(
            'Error: the arguments for the "%s" tool call could not be parsed as valid JSON%s. '
            .'The tool was NOT executed. Your input was not empty; it was malformed or cut off. '
            .'Retry the call with valid, more concise arguments.',
            $toolCall->name,
            $truncated ? ' because your response hit the maximum output token limit' : '',
        );
    }

    protected function isValidJson(string $string): bool
    {
        if ($string === '' || $string === '0') {
            return false;
        }

        try {
            json_decode($string, true, 512, JSON_THROW_ON_ERROR);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $message
     */
    protected function processMessage(array $message): null|StreamEvent|Generator
    {
        if ($message['headers'][':message-type'] === 'exception') {
            $this->handleException($message);
        }

        $json = json_decode((string) $message['payload'], true);

        return match ($message['headers'][':event-type'] ?? null) {
            'messageStart' => $this->handleMessageStart($json),
            'contentBlockStart' => $this->handleContentBlockStart($json),
            'contentBlockDelta' => $this->handleContentBlockDelta($json),
            'contentBlockStop' => $this->handleContentBlockStop($json),
            'messageStop' => $this->handleMessageStop($json),
            'metadata' => $this->handleMetadata($json),
            'internalServerException',
            'throttlingException',
            'modelStreamErrorException',
            'serviceUnavailableException',
            'validationException' => $this->handleError($json),
            default => $this->unknownMessage($message),
        };
    }

    /**
     * @param  array<string, mixed>  $message
     */
    protected function unknownMessage(array $message): string
    {
        return $message['headers'][':event-type'] ?? throw new PrismException(
            'Unknown message format: '.json_encode(
                [...$message, 'payload' => (string) $message['payload']],
                JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR
            )
        );
    }

    /**
     * @param  array<string, mixed>  $event
     */
    protected function handleContentBlockStart(array $event): ?StreamEvent
    {
        $blockType = (bool) data_get($event, 'start.toolUse')
            ? 'tool_use' : 'text';

        $blockIndex = (int) data_get($event, 'contentBlockIndex');

        $this->state->withBlockContext($blockIndex, $blockType);

        if ($blockType === 'tool_use') {
            $this->state->addToolCall($blockIndex, [
                'id' => data_get($event, 'start.toolUse.toolUseId'),
                'name' => data_get($event, 'start.toolUse.name'),
                'input' => '',
            ]);

            return null;
        }

        return new TextStartEvent(
            id: EventID::generate(),
            timestamp: time(),
            messageId: $this->state->messageId()
        );
    }

    /**
     * @param  array<string, mixed>  $event
     */
    protected function handleContentBlockDelta(array $event): null|StreamEvent|Generator
    {
        $this->state->withBlockIndex($event['contentBlockIndex']);
        $delta = $event['delta'];

        return match (array_keys($delta)[0] ?? null) {
            'text' => $this->handleTextDelta($delta['text']),
            'citation' => $this->handleCitationDelta($delta['citation']),
            'reasoningContent' => $this->handleReasoningContentDelta($delta['reasoningContent']),
            'toolUse' => $this->handleToolUseDelta($delta['toolUse']),
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $event
     */
    protected function handleContentBlockStop(array $event): ?StreamEvent
    {
        $result = match ($this->state->currentBlockType()) {
            'text' => new TextCompleteEvent(
                id: EventID::generate(),
                timestamp: time(),
                messageId: $this->state->messageId()
            ),
            'tool_use' => $this->handleToolUseComplete(),
            'thinking' => new ThinkingCompleteEvent(
                id: EventID::generate(),
                timestamp: time(),
                reasoningId: $this->state->reasoningId()
            ),
            default => null,
        };

        $this->state->resetBlockContext();

        return $result;
    }

    /**
     * @param  array<string, mixed>  $event
     */
    protected function handleMessageStart(array $event): StreamStartEvent
    {
        $this->state
            ->withMessageId(EventID::generate());

        return new StreamStartEvent(
            id: EventID::generate(),
            timestamp: time(),
            model: $this->state->model(),
            provider: Bedrock::KEY,
        );
    }

    /**
     * @param  array<string, mixed>  $event
     */
    protected function handleMessageStop(array $event): void
    {
        $this->state->withFinishReason(FinishReasonMap::map(data_get($event, 'stopReason')));
    }

    /**
     * @param  array<string, mixed>  $event
     */
    protected function handleMetadata(array $event): StreamEndEvent
    {
        return new StreamEndEvent(
            id: EventID::generate(),
            timestamp: time(),
            finishReason: $this->state->finishReason() ?? throw new PrismException('Finish reason not set'),
            usage: new Usage(
                promptTokens: data_get($event, 'usage.inputTokens', 0),
                completionTokens: data_get($event, 'usage.outputTokens', 0),
                cacheWriteInputTokens: data_get($event, 'usage.cacheWriteInputTokens', 0),
                cacheReadInputTokens: data_get($event, 'usage.cacheReadInputTokens', 0),
            ),
            citations: $this->state->citations() !== [] ? $this->state->citations() : null
        );
    }

    /**
     * @param  array<string, mixed>  $contentBlock
     */
    protected function handleToolUseStart(array $contentBlock): null
    {
        $blockIndex = $this->state->currentBlockIndex();
        if ($this->state->currentBlockType() !== null && $blockIndex !== null) {
            $this->state->addToolCall($blockIndex, [
                'id' => $contentBlock['id'] ?? EventID::generate(),
                'name' => $contentBlock['name'] ?? 'unknown',
                'input' => '',
            ]);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $event
     * @return never
     */
    protected function handleException(array $event): void
    {
        $json = json_decode((string) $event['payload'], true);

        throw tap(new PrismBedrockException(sprintf(
            'Bedrock Converse Stream Exception: %s',
            $json['message'] ?? 'Unknown error'
        )))->retryable($json['retryable'] ?? false);
    }

    /**
     * @param  array<string, mixed>  $event
     * @return never
     */
    protected function handleError(array $event)
    {
        if ($event[':headers']['event-type'] === 'throttlingException') {
            throw PrismRateLimitedException::make();
        }

        throw PrismException::providerResponseError(vsprintf(
            'Bedrock Converse Stream Error: %s',
            $event[':headers']['event-type']
        ));
    }

    protected function handleTextDelta(string $text): ?TextDeltaEvent
    {
        if ($text === '') {
            return null;
        }

        $this->state->appendText($text);

        return new TextDeltaEvent(
            id: EventID::generate(),
            timestamp: time(),
            delta: $text,
            messageId: $this->state->messageId()
        );
    }

    /**
     * @param  array<string, mixed>  $citationData
     */
    protected function handleCitationDelta(array $citationData): CitationEvent
    {
        // Map citation data using CitationsMapper
        $citation = CitationsMapper::mapCitationFromConverse($citationData);

        // Create MessagePartWithCitations for aggregation
        $messagePartWithCitations = new MessagePartWithCitations(
            outputText: $this->state->currentText(),
            citations: [$citation]
        );

        // Store for later aggregation
        $this->state->addCitation($messagePartWithCitations);

        return new CitationEvent(
            id: EventID::generate(),
            timestamp: time(),
            citation: $citation,
            messageId: $this->state->messageId(),
            blockIndex: $this->state->currentBlockIndex()
        );
    }

    /**
     * @param  array<string, mixed>  $reasoningContent
     * @return Generator<StreamEvent>
     */
    protected function handleReasoningContentDelta(array $reasoningContent): Generator
    {
        if (isset($reasoningContent['signature'])) {
            $this->state->appendThinkingSignature($reasoningContent['signature']);
        }

        $thinking = $reasoningContent['text'] ?? '';

        if ($thinking === '') {
            return;
        }

        $this->state->withBlockType('thinking');

        if (! $this->state->reasoningId()) {
            $this->state->withReasoningId(EventID::generate());

            yield new ThinkingStartEvent(
                id: EventID::generate(),
                timestamp: time(),
                reasoningId: $this->state->reasoningId()
            );
        }

        $this->state->appendThinking($thinking);

        yield new ThinkingEvent(
            id: EventID::generate(),
            timestamp: time(),
            delta: $thinking,
            reasoningId: $this->state->reasoningId()
        );
    }

    /**
     * @param  array<string, mixed>  $toolUse
     */
    protected function handleToolUseDelta(array $toolUse): null
    {
        $jsonDelta = data_get($toolUse, 'input');

        $blockIndex = $this->state->currentBlockIndex();

        if ($blockIndex !== null) {
            $this->state->appendToolCallInput($blockIndex, $jsonDelta);
        }

        return null;
    }

    protected function handleToolUseComplete(): ?ToolCallEvent
    {
        $blockIndex = $this->state->currentBlockIndex();
        if ($blockIndex === null) {
            return null;
        }

        $toolCall = $this->state->toolCalls()[$blockIndex];
        $input = $toolCall['input'];

        $input = $this->parseToolInput($toolCall['id'], $input);

        $toolCallObj = new ToolCall(
            id: $toolCall['id'],
            name: $toolCall['name'],
            arguments: $input,
        );

        return new ToolCallEvent(
            id: EventID::generate(),
            timestamp: time(),
            toolCall: $toolCallObj,
            messageId: $this->state->messageId()
        );
    }
}

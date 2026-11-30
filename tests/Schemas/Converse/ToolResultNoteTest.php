<?php

declare(strict_types=1);

namespace Tests\Schemas\Converse;

use Closure;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Bedrock\Enums\BedrockSchema;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Text\Request as PrismRequest;
use Tests\Fixtures\FixtureResponse;

function noteTools(): array
{
    return [
        Tool::as('weather')
            ->for('weather')
            ->withStringParameter('city', 'The city')
            ->using(fn (string $city): string => 'sunny'),
        Tool::as('search')
            ->for('search')
            ->withStringParameter('query', 'The query')
            ->using(fn (string $query): string => 'in detroit'),
    ];
}

function textPayloads(?Closure $note, bool $cacheLastMessage = false): array
{
    Http::swap(new Factory);
    FixtureResponse::fakeResponseSequence('converse', 'converse/generate-text-with-multiple-tool-calls');

    Prism::text()
        ->using('bedrock', 'us.amazon.nova-micro-v1:0')
        ->withProviderOptions(array_filter([
            'toolResultNote' => $note,
            'cacheLastMessage' => $cacheLastMessage ?: null,
        ]))
        ->withPrompt('Where is the tigers game and what will the weather be like?')
        ->withMaxSteps(3)
        ->withTools(noteTools())
        ->asText();

    return collect(Http::recorded())
        ->map(fn (array $pair): array => json_decode($pair[0]->body(), true))
        ->all();
}

function streamPayloads(?Closure $note, bool $cacheLastMessage = false): array
{
    Http::swap(new Factory);
    $files = [
        FixtureResponse::filePath('converse/stream-with-reasoning-then-tool-use-1.sse'),
        FixtureResponse::filePath('converse/stream-with-reasoning-then-tool-use-1.sse'),
        FixtureResponse::filePath('converse/stream-with-reasoning-then-tool-use-2.sse'),
    ];
    $payloads = [];

    Http::fake(function (Request $request) use (&$payloads, &$files) {
        $payloads[] = json_decode($request->body(), true);

        return Http::response(file_get_contents(array_shift($files)), 200, ['Content-Type' => 'text/event-stream']);
    });

    $events = Prism::text()
        ->using('bedrock', 'us.anthropic.claude-sonnet-4-20250514-v1:0')
        ->withProviderOptions(array_filter([
            'apiSchema' => BedrockSchema::Converse,
            'toolResultNote' => $note,
            'cacheLastMessage' => $cacheLastMessage ?: null,
            'additionalModelRequestFields' => ['thinking' => ['type' => 'enabled', 'budget_tokens' => 1024]],
        ]))
        ->withTools([
            Tool::as('search')->for('search')->withStringParameter('query', 'The query')->using(fn (string $query): string => 'found'),
        ])
        ->withMaxSteps(3)
        ->withPrompt('Look up the contact named Nyx')
        ->asStream();

    foreach ($events as $event) {
        //
    }

    return $payloads;
}

function withoutCachePoints(array $messages): array
{
    return array_map(fn (array $message): array => [
        ...$message,
        'content' => array_values(array_filter($message['content'], fn (array $block): bool => ! isset($block['cachePoint']))),
    ], $messages);
}

function expectPrefixPreserving(array $payloads): void
{
    expect($payloads)->toHaveCount(3);

    foreach ([1, 2] as $step) {
        $previous = withoutCachePoints($payloads[$step - 1]['messages']);
        $current = withoutCachePoints($payloads[$step]['messages']);

        expect(json_encode(array_slice($current, 0, count($previous))))->toBe(json_encode($previous));
        expect(count($current))->toBeGreaterThan(count($previous));
    }
}

dataset('handlers', [
    'text' => [fn (?Closure $note, bool $cache = false): array => textPayloads($note, $cache)],
    'stream' => [fn (?Closure $note, bool $cache = false): array => streamPayloads($note, $cache)],
]);

it('appends the note as a text block after the toolResult blocks', function (Closure $run): void {
    $payloads = $run(fn (PrismRequest $request, int $depth): string => "note-{$depth}");

    foreach ([1, 2] as $step) {
        $message = collect($payloads[$step]['messages'])->last();

        expect($message['role'])->toBe('user');
        expect($message['content'][0])->toHaveKey('toolResult');
        expect(collect($message['content'])->last())->toBe(['text' => "note-{$step}"]);
    }

    expect(collect($payloads[1]['messages'])->pluck('role')->all())->toBe(['user', 'assistant', 'user']);
    expect(collect($payloads[2]['messages'])->pluck('role')->all())->toBe(['user', 'assistant', 'user', 'assistant', 'user']);
})->with('handlers');

it('keeps earlier notes byte-identical when later notes are added', function (Closure $run): void {
    $payloads = $run(fn (PrismRequest $request, int $depth): string => "note-{$depth}");

    expect(json_encode($payloads[2]['messages'][2]))->toBe(json_encode($payloads[1]['messages'][2]));
})->with('handlers');

it('is backwards compatible when the callback is absent, null or empty', function (Closure $run): void {
    $baseline = $run(null);

    expect($run(fn (): ?string => null))->toBe($baseline);
    expect($run(fn (): string => ''))->toBe($baseline);
})->with('handlers');

it('does not touch tools or the system prompt when notes are added', function (Closure $run): void {
    $baseline = $run(null);
    $withNotes = $run(fn (): string => 'a note');

    foreach ($baseline as $index => $payload) {
        expect($withNotes[$index]['toolConfig']['tools'])->toBe($payload['toolConfig']['tools']);
        expect($withNotes[$index]['system'] ?? null)->toBe($payload['system'] ?? null);
    }
})->with('handlers');

it('passes the request and the number of completed steps to the callback', function (Closure $run): void {
    $depths = [];

    $run(function (PrismRequest $request, int $depth) use (&$depths): string {
        $depths[] = $depth;

        return 'note';
    });

    expect($depths)->toBe([1, 2]);
})->with('handlers');

it('extends the previous payload without changing earlier bytes across a multi-step loop', function (Closure $run): void {
    expectPrefixPreserving($run(fn (PrismRequest $request, int $depth): string => "note-{$depth}", true));
})->with('handlers');

it('keeps a single cache point at the very end of the last message, after the note', function (Closure $run): void {
    $payloads = $run(fn (PrismRequest $request, int $depth): string => "note-{$depth}", true);

    foreach ($payloads as $index => $payload) {
        $cachePoints = collect($payload['messages'])->flatMap(fn (array $message): array => $message['content'])->filter(fn (array $block): bool => isset($block['cachePoint']));

        expect($cachePoints)->toHaveCount(1);
        expect(collect(collect($payload['messages'])->last()['content'])->last())->toBe(['cachePoint' => ['type' => 'default']]);

        if ($index > 0) {
            $content = collect($payload['messages'])->last()['content'];

            expect($content[count($content) - 2])->toBe(['text' => "note-{$index}"]);
        }
    }
})->with('handlers');

it('round-trips reasoning blocks untouched when notes are added at later steps', function (): void {
    $payloads = streamPayloads(fn (PrismRequest $request, int $depth): string => "note-{$depth}", true);

    $reasoning = fn (array $payload): array => collect($payload['messages'])
        ->where('role', 'assistant')
        ->map(fn (array $message): array => $message['content'][0])
        ->values()
        ->all();

    expect($reasoning($payloads[1]))->each->toHaveKey('reasoningContent');
    expect(json_encode($reasoning($payloads[2])[0]))->toBe(json_encode($reasoning($payloads[1])[0]));
    expect($reasoning($payloads[2]))->toHaveCount(2);
    expect($reasoning($payloads[2])[0]['reasoningContent']['reasoningText']['signature'])->toBe('sig-EqUCCkgICBABGAIiQI3example1234567890');
});

it('keeps a start note on the first user message byte-identical across every step and before the cache point', function (): void {
    Http::swap(new Factory);
    FixtureResponse::fakeResponseSequence('converse', 'converse/generate-text-with-multiple-tool-calls');

    Prism::text()
        ->using('bedrock', 'us.amazon.nova-micro-v1:0')
        ->withProviderOptions(['cacheLastMessage' => true])
        ->withMessages([(new \Prism\Prism\ValueObjects\Messages\UserMessage('Where is the tigers game?'))->withProviderOptions(['trailingText' => 'start note'])])
        ->withMaxSteps(3)
        ->withTools(noteTools())
        ->asText();

    $payloads = collect(Http::recorded())->map(fn (array $pair): array => json_decode($pair[0]->body(), true))->all();

    expect($payloads[0]['messages'][0]['content'])->toBe([
        ['text' => 'Where is the tigers game?'],
        ['text' => 'start note'],
        ['cachePoint' => ['type' => 'default']],
    ]);
    expect(json_encode(withoutCachePoints([$payloads[2]['messages'][0]])))->toBe(json_encode(withoutCachePoints([$payloads[0]['messages'][0]])));
    expect(collect($payloads[2]['messages'][0]['content'])->pluck('text')->filter()->all())->toBe(['Where is the tigers game?', 'start note']);
});

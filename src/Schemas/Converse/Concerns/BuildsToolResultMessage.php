<?php

declare(strict_types=1);

namespace Prism\Bedrock\Schemas\Converse\Concerns;

use Prism\Prism\Text\Request;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolResult;

trait BuildsToolResultMessage
{
    /**
     * @param  ToolResult[]  $toolResults
     */
    protected function toolResultMessage(Request $request, array $toolResults, int $depth): ToolResultMessage
    {
        return tap(
            new ToolResultMessage($toolResults),
            fn (ToolResultMessage $message): ToolResultMessage => $message->withProviderOptions(
                $this->toolResultNote($request, $depth)
            )
        );
    }

    /**
     * @return array<string, string>
     */
    private function toolResultNote(Request $request, int $depth): array
    {
        $callback = $request->providerOptions('toolResultNote');

        return match (true) {
            ! is_callable($callback) => [],
            default => with(
                $callback($request, $depth),
                fn (mixed $note): array => is_string($note) && $note !== '' ? ['trailingText' => $note] : []
            ),
        };
    }
}

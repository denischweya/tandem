<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Scheduling;

use App\Domain\Scheduling\BusyBlock;
use DateTimeImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class SyncBusyBlocksRequest extends FormRequest
{
    // An RFC 3339 instant with an explicit offset or Z - a naive local time is refused.
    public const INSTANT = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/';

    public const MAX_BLOCKS = 1000;

    public const MAX_WINDOW_DAYS = 180;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'window_start' => ['required', 'string', 'regex:'.self::INSTANT],
            'window_end' => ['required', 'string', 'regex:'.self::INSTANT],
            'blocks' => ['present', 'array', 'max:'.self::MAX_BLOCKS],
            'blocks.*' => ['array'],
            'blocks.*.start' => ['required', 'string', 'regex:'.self::INSTANT],
            'blocks.*.end' => ['required', 'string', 'regex:'.self::INSTANT],
            'blocks.*.tentative' => ['sometimes', 'boolean'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $start = new DateTimeImmutable($this->string('window_start')->toString());
            $end = new DateTimeImmutable($this->string('window_end')->toString());

            if ($end <= $start) {
                $validator->errors()->add('window_end', 'The window must end after it starts.');
            } elseif ($end->getTimestamp() - $start->getTimestamp() > self::MAX_WINDOW_DAYS * 86400) {
                $validator->errors()->add('window_end', 'The window may span at most '.self::MAX_WINDOW_DAYS.' days.');
            }

            foreach ($this->rawBlocks() as $index => $block) {
                if (new DateTimeImmutable($block['end']) <= new DateTimeImmutable($block['start'])) {
                    $validator->errors()->add("blocks.{$index}.end", 'A busy block must end after it starts.');
                }
            }
        }];
    }

    public function windowStart(): DateTimeImmutable
    {
        return new DateTimeImmutable($this->string('window_start')->toString());
    }

    public function windowEnd(): DateTimeImmutable
    {
        return new DateTimeImmutable($this->string('window_end')->toString());
    }

    /** @return list<BusyBlock> */
    public function blocks(): array
    {
        return array_map(fn (array $block): BusyBlock => new BusyBlock(
            new DateTimeImmutable($block['start']),
            new DateTimeImmutable($block['end']),
            $block['tentative'],
        ), $this->rawBlocks());
    }

    /** @return list<array{start: string, end: string, tentative: bool}> */
    private function rawBlocks(): array
    {
        $blocks = $this->input('blocks');

        if (! is_array($blocks)) {
            return [];
        }

        $out = [];

        foreach (array_values($blocks) as $block) {
            if (! is_array($block) || ! is_string($block['start'] ?? null) || ! is_string($block['end'] ?? null)) {
                continue;
            }

            $out[] = [
                'start' => $block['start'],
                'end' => $block['end'],
                'tentative' => filter_var($block['tentative'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ];
        }

        return $out;
    }
}

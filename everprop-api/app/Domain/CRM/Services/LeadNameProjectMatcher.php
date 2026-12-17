<?php

namespace App\Domain\CRM\Services;

use Illuminate\Support\Str;

final class LeadNameProjectMatcher
{
    private const GENERIC_WORDS = ['loteo', 'lote', 'barrio', 'edificio', 'proyecto', 'la', 'los', 'las'];

    /** @var list<array{id: int, name: string, words: list<string>}> */
    private array $projects = [];

    /** @param iterable<object{id: int, name: string}> $projects */
    public function __construct(iterable $projects)
    {
        foreach ($projects as $project) {
            $words = array_values(array_diff(array_column($this->tokens($project->name), 'word'), self::GENERIC_WORDS));
            if ($words !== []) {
                $reference = ['id' => $project->id, 'name' => $project->name];
                $this->projects[] = $reference + ['words' => $words];
                // La variante completa permite retirar el artículo solo cuando forma parte del proyecto.
                if ($words[0] === 'el' && count($words) > 1) {
                    $this->projects[] = $reference + ['words' => array_slice($words, 1)];
                }
            }
        }
    }

    /** @return array{projectId: int|null, project: string, proposedName: string, ambiguous: bool} */
    public function match(string $name): array
    {
        $tokens = $this->tokens($name);
        $significant = array_values(array_filter(array_keys($tokens), fn (int $index): bool => ! in_array($tokens[$index]['word'], self::GENERIC_WORDS, true)));
        $words = array_map(fn (int $index): string => $tokens[$index]['word'], $significant);
        $matches = [];
        foreach ($this->projects as $project) {
            $length = count($project['words']);
            foreach ($words as $position => $word) {
                if ($word !== $project['words'][0] || array_slice($words, $position, $length) !== $project['words']) {
                    continue;
                }
                $first = $significant[$position];
                while ($first > 0 && in_array($tokens[$first - 1]['word'], self::GENERIC_WORDS, true)) {
                    $previousEnd = $tokens[$first - 1]['end'];
                    if (preg_match('/^\s+$/u', substr($name, $previousEnd, $tokens[$first]['start'] - $previousEnd)) !== 1) {
                        break;
                    }
                    $first--;
                }
                $matches[] = $project + ['start' => $tokens[$first]['start'], 'end' => $tokens[$significant[$position + $length - 1]]['end']];
            }
        }

        $best = array_values(array_filter($matches, static function (array $match) use ($matches): bool {
            foreach ($matches as $other) {
                if (count($other['words']) > count($match['words']) && $other['start'] <= $match['start'] && $other['end'] >= $match['end']) {
                    return false;
                }
            }

            return true;
        }));

        if (count($best) !== 1) {
            return [
                'projectId' => null, 'project' => implode(' | ', array_unique(array_column($best, 'name'))),
                'proposedName' => $name, 'ambiguous' => $best !== [],
            ];
        }

        $match = $best[0];

        return [
            'projectId' => $match['id'], 'project' => $match['name'],
            'proposedName' => $this->withoutFragment($name, $match['start'], $match['end']), 'ambiguous' => false,
        ];
    }

    /** @return list<array{word: string, start: int, end: int}> */
    private function tokens(string $text): array
    {
        preg_match_all('/[\p{L}\p{M}\p{N}]+/u', $text, $matches, PREG_OFFSET_CAPTURE);

        return array_map(static fn (array $token): array => [
            'word' => strtolower(Str::ascii($token[0])), 'start' => $token[1], 'end' => $token[1] + strlen($token[0]),
        ], $matches[0]);
    }

    private function withoutFragment(string $name, int $start, int $end): string
    {
        $left = rtrim(substr($name, 0, $start));
        $right = ltrim(substr($name, $end));
        foreach (['(' => ')', '[' => ']', '{' => '}'] as $open => $close) {
            if (str_ends_with($left, $open) && str_starts_with($right, $close)) {
                $left = substr($left, 0, -1);
                $right = substr($right, 1);
                break;
            }
        }
        $left = (string) preg_replace('~[\s,\-–—|/;_:]+$~u', '', $left);
        $right = (string) preg_replace('~^[\s,\-–—|/;_:]+~u', '', $right);

        return trim((string) preg_replace('/\s+/u', ' ', "$left $right"));
    }
}

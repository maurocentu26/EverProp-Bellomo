<?php

namespace App\Domain\CRM\Services;

use Illuminate\Support\Str;

final class LeadNameProjectMatcher
{
    private const GENERIC_WORDS = ['loteo', 'lote', 'barrio', 'edificio', 'proyecto', 'la', 'los', 'las'];

    private const PHASE_SUFFIX = '/\A(?:[0-9]+|m{0,3}(?:cm|cd|d?c{0,3})(?:xc|xl|l?x{0,3})(?:ix|iv|v?i{0,3}))\z/';

    /** @var list<array{id: int, name: string, words: list<string>, requiresReview: bool, allowProjectOnly: bool}> */
    private array $projects = [];

    /**
     * @param  iterable<object{id: int, name: string}>  $projects
     * @param  list<string>  $allowProjectOnly  Exact project names explicitly allowed when the lead name is only the project.
     */
    public function __construct(iterable $projects, array $allowProjectOnly = [])
    {
        $allowedLookup = array_fill_keys(
            array_map(static fn (string $name): string => strtolower(Str::ascii(trim($name))), $allowProjectOnly),
            true,
        );
        foreach ($projects as $project) {
            $words = array_values(array_diff(array_column($this->tokens($project->name), 'word'), self::GENERIC_WORDS));
            if ($words === []) {
                continue;
            }
            $reference = [
                'id' => $project->id,
                'name' => $project->name,
                'allowProjectOnly' => isset($allowedLookup[strtolower(Str::ascii(trim($project->name)))]),
            ];
            $this->projects[] = $reference + ['words' => $words, 'requiresReview' => false];
            if (count($words) < 2) {
                continue;
            }

            // Un artículo o un número de fase omitido aporta un candidato, no una asociación automática.
            if ($words[0] === 'el') {
                $this->projects[] = $reference + ['words' => array_slice($words, 1), 'requiresReview' => true];
            }
            if (preg_match(self::PHASE_SUFFIX, $words[array_key_last($words)]) === 1) {
                $this->projects[] = $reference + ['words' => array_slice($words, 0, -1), 'requiresReview' => true];
            }
        }
    }

    /** @return array{projectId: int|null, project: string, proposedName: string, ambiguous: bool} */
    public function match(string $name): array
    {
        $best = $this->bestMatches($name);
        if (count($best) !== 1 || $best[0]['requiresReview']) {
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

    /**
     * EVP-336: an advisor confirms each suggestion, so ties and omitted articles or phases are offered as candidates
     * instead of being dropped. A lone leading word that may be the contact's first name ("Rocío Pérez") still is not.
     *
     * @return list<array{projectId: int, project: string, proposedName: string}>
     */
    public function candidates(string $name): array
    {
        $candidates = [];
        foreach ($this->bestMatches($name) as $match) {
            if (! $match['firstNameRisk'] && ! isset($candidates[$match['id']])) {
                $candidates[$match['id']] = [
                    'projectId' => $match['id'], 'project' => $match['name'],
                    'proposedName' => $this->withoutFragment($name, $match['start'], $match['end']),
                ];
            }
        }

        return array_values($candidates);
    }

    /** @return list<array{id: int, name: string, words: list<string>, requiresReview: bool, firstNameRisk: bool, start: int, end: int}> */
    private function bestMatches(string $name): array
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
                // Una primera palabra suelta puede ser el nombre de pila del contacto, salvo proyecto único confirmado explícitamente.
                $isExactProjectOnly = $project['allowProjectOnly'] && $first === 0 && count($tokens) === $length && $position === 0;
                $match = $project;
                $match['firstNameRisk'] = ! $isExactProjectOnly && $length === 1 && $position === 0 && $first === $significant[$position];
                $match['requiresReview'] = $project['requiresReview'] || $match['firstNameRisk'];
                $matches[] = $match + ['start' => $tokens[$first]['start'], 'end' => $tokens[$significant[$position + $length - 1]]['end']];
            }
        }

        return array_values(array_filter($matches, static function (array $match) use ($matches): bool {
            foreach ($matches as $other) {
                if (count($other['words']) > count($match['words'])
                    && $other['start'] <= $match['start'] && $other['end'] >= $match['end']
                    && (! $other['requiresReview'] || $match['requiresReview'])) {
                    return false;
                }
            }

            return true;
        }));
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
        $boundarySeparators = '~^[\s,\-–—|/;_:]+|[\s,\-–—|/;_:]+$~u';
        $left = (string) preg_replace($boundarySeparators, '', $left);
        $right = (string) preg_replace($boundarySeparators, '', $right);

        return trim((string) preg_replace('/\s+/u', ' ', "$left $right"));
    }
}

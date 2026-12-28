<?php

namespace App\Domain\CRM\Services;

use Illuminate\Support\Str;

final class LeadNameProjectMatcher
{
    private const GENERIC_WORDS = ['loteo', 'lote', 'barrio', 'edificio', 'proyecto', 'la', 'los', 'las'];

    private const PHASE_SUFFIX = '/\A(?:[0-9]+|m{0,3}(?:cm|cd|d?c{0,3})(?:xc|xl|l?x{0,3})(?:ix|iv|v?i{0,3}))\z/';

    private const PARTICLES = ['el', 'de', 'del'];

    private const ROMAN = ['i' => 1, 'v' => 5, 'x' => 10, 'l' => 50, 'c' => 100, 'd' => 500, 'm' => 1000];

    /** @var list<array{id: int, name: string, words: list<string>, requiresReview: bool, allowProjectOnly: bool}> */
    private array $projects = [];

    /** @var list<array{id: int, name: string, phase: int|null, note: list<string>, stems: array<int|string, int>}> */
    private array $suggestable = [];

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
            $this->addSuggestable($project->id, $project->name);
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
     * EVP-336: an advisor confirms each suggestion, so this search is looser than match(): it ignores spaces
     * ("Valleverde"), accepts a typo, the end of a long name ("San Pedrito") and either numeral style ("Huasi 2"), and
     * offers every phase when none is typed. A lone leading word followed by more text may be the contact's first name
     * ("Rocío Pérez") and is not suggested; a name that is only the project ("Arbolada") is, with an empty proposed name.
     *
     * @return list<array{projectId: int, project: string, proposedName: string}>
     */
    public function candidates(string $name): array
    {
        $tokens = $this->suggestionTokens($name);
        $significant = array_values(array_filter(array_keys($tokens), fn (int $index): bool => ! in_array($tokens[$index]['word'], self::GENERIC_WORDS, true)));
        $matches = [];
        foreach ($this->suggestable as $project) {
            foreach ($project['stems'] as $stem => $wordCount) {
                $stem = (string) $stem;
                foreach ($significant as $position => $from) {
                    $typed = '';
                    for ($end = $position; $end < count($significant) && strlen($typed) <= strlen($stem); $end++) {
                        $typed .= $tokens[$significant[$end]]['word'];
                        // A typo never absorbs an extra word: in "Colina B" the initial is not part of Colinas.
                        if ($typed !== $stem && ($end - $position >= $wordCount || ! $this->isTypo($typed, $stem))) {
                            continue;
                        }
                        $to = $significant[$end];
                        $hasPhase = $project['phase'] !== null && isset($tokens[$to + 1]) && $this->phase($tokens[$to + 1]['word']) === $project['phase'];
                        $to += $hasPhase ? 1 : 0;
                        $cut = $tokens[$to]['end'];
                        $noteLength = count($project['note']);
                        $hasNote = $noteLength > 0 && array_column(array_slice($tokens, $to + 1, $noteLength), 'word') === $project['note'];
                        if ($hasNote) {
                            $to += $noteLength;
                            $opensNote = str_contains(substr($name, $cut, $tokens[$to]['start'] - $cut), '(');
                            $cut = $tokens[$to]['end'];
                            $cut += $opensNote && substr($name, $cut, 1) === ')' ? 1 : 0;
                        }
                        $first = $this->withLeadingGenerics($name, $tokens, $from);
                        $proposedName = $this->withoutFragment($name, $tokens[$first]['start'], $cut);
                        $isOnlyProject = ! $this->hasPersonName($proposedName);
                        if ($wordCount === 1 && $end === $position && ! $hasPhase && ! $hasNote && $position === 0 && $first === $from && ! $isOnlyProject) {
                            continue;
                        }
                        $matches[] = [
                            'id' => $project['id'], 'name' => $project['name'], 'exact' => $typed === $stem, 'from' => $from, 'to' => $to,
                            'proposedName' => $isOnlyProject ? '' : $proposedName,
                        ];
                    }
                }
            }
        }

        // A typo only counts when nothing was written exactly; then the longest mention wins ("Arbolada 2" over "Arbolada").
        $exact = array_filter($matches, static fn (array $match): bool => $match['exact']);
        $matches = $exact !== [] ? $exact : $matches;
        $candidates = [];
        foreach ($matches as $match) {
            foreach ($matches as $other) {
                if ($other['from'] <= $match['from'] && $other['to'] >= $match['to'] && $other['to'] - $other['from'] > $match['to'] - $match['from']) {
                    continue 2;
                }
            }
            $candidates[$match['id']] ??= ['projectId' => $match['id'], 'project' => $match['name'], 'proposedName' => $match['proposedName']];
        }

        return array_values($candidates);
    }

    /**
     * Stores the ways to write the project, joined without spaces, with their word count. The phase number and the note in
     * parentheses of "Huasi V (Córdoba)" go apart: both are optional when typing the name.
     */
    private function addSuggestable(int $id, string $name): void
    {
        $wordsOf = fn (string $text): array => array_column($this->suggestionTokens($text), 'word');
        $note = preg_match('/\(([^)]*)\)\s*\z/u', $name, $found) === 1 ? $wordsOf($found[1]) : [];
        $words = array_values(array_diff($wordsOf((string) preg_replace('/\([^)]*\)\s*\z/u', '', $name)), self::GENERIC_WORDS));
        if ($words === []) {
            $note = [];
            $words = array_values(array_diff($wordsOf($name), self::GENERIC_WORDS));
        }
        if ($words === []) {
            return;
        }
        $phase = count($words) > 1 ? $this->phase($words[array_key_last($words)]) : null;
        if ($phase !== null) {
            array_pop($words);
        }

        $stems = [implode('', $words) => count($words)];
        $withoutDe = array_diff($words, ['de', 'del']);
        if ($withoutDe !== []) {
            $stems[implode('', $withoutDe)] ??= count($withoutDe);
        }
        foreach (array_keys($words) as $offset) {
            $ending = array_slice($words, $offset);
            // A single word is not enough: "Juan Pablo" or "María Emilia" would match San Pablo and Santa Emilia.
            $isDistinctive = count(array_diff($ending, self::PARTICLES)) >= 2 || ($offset === 1 && $words[0] === 'el');
            if ($isDistinctive && ! in_array($ending[0], self::PARTICLES, true)) {
                $stems[implode('', $ending)] ??= count($ending);
            }
        }
        $this->suggestable[] = ['id' => $id, 'name' => $name, 'phase' => $phase, 'note' => $note, 'stems' => $stems];
    }

    /** One letter of difference in a long word, never the first: "Arboleda" is Arbolada, "Molinas" is not Colinas. */
    private function isTypo(string $typed, string $stem): bool
    {
        return strlen($stem) >= 7 && $typed[0] === $stem[0] && ctype_alpha($typed.$stem)
            && abs(strlen($typed) - strlen($stem)) <= 1 && levenshtein($typed, $stem) === 1;
    }

    private function phase(string $word): ?int
    {
        if (ctype_digit($word)) {
            return (int) $word;
        }
        if (preg_match(self::PHASE_SUFFIX, $word) !== 1) {
            return null;
        }
        $total = $previous = 0;
        foreach (array_reverse(str_split($word)) as $letter) {
            $value = self::ROMAN[$letter];
            $total += $value < $previous ? -$value : $value;
            $previous = $value;
        }

        return $total;
    }

    /** Whether something other than generic words, articles or numbers is left: "Arbolada lote 5" names no one. */
    private function hasPersonName(string $text): bool
    {
        foreach ($this->suggestionTokens($text) as $token) {
            if (! in_array($token['word'], [...self::GENERIC_WORDS, ...self::PARTICLES], true) && ! ctype_digit($token['word'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Index of the first generic word written right before the project ("Loteo La Arbolada").
     *
     * @param  list<array{word: string, start: int, end: int}>  $tokens
     */
    private function withLeadingGenerics(string $name, array $tokens, int $first): int
    {
        while ($first > 0 && in_array($tokens[$first - 1]['word'], self::GENERIC_WORDS, true)) {
            $previousEnd = $tokens[$first - 1]['end'];
            if (preg_match('/^\s+$/u', substr($name, $previousEnd, $tokens[$first]['start'] - $previousEnd)) !== 1) {
                break;
            }
            $first--;
        }

        return $first;
    }

    /** @return list<array{id: int, name: string, words: list<string>, requiresReview: bool, start: int, end: int}> */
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
                $first = $this->withLeadingGenerics($name, $tokens, $significant[$position]);
                // Una primera palabra suelta puede ser el nombre de pila del contacto, salvo proyecto único confirmado explícitamente.
                $isExactProjectOnly = $project['allowProjectOnly'] && $first === 0 && count($tokens) === $length && $position === 0;
                $match = $project;
                $match['requiresReview'] = $project['requiresReview']
                    || (! $isExactProjectOnly && $length === 1 && $position === 0 && $first === $significant[$position]);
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
    private function tokens(string $text, string $pattern = '/[\p{L}\p{M}\p{N}]+/u'): array
    {
        preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE);

        return array_map(static fn (array $token): array => [
            'word' => strtolower(Str::ascii($token[0])), 'start' => $token[1], 'end' => $token[1] + strlen($token[0]),
        ], $matches[0]);
    }

    /**
     * Same words with letters and digits apart, so "Arbolada2" keeps its phase.
     *
     * @return list<array{word: string, start: int, end: int}>
     */
    private function suggestionTokens(string $text): array
    {
        $tokens = $this->tokens($text, '/\p{N}+|[\p{L}\p{M}]+/u');

        return array_values(array_filter($tokens, static fn (array $token): bool => $token['word'] !== ''));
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

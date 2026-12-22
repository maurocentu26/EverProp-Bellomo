<?php

namespace App\Domain\AgentRuntime\Knowledge;

use App\Domain\Inventory\Enums\ProjectStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Normalizer;

/**
 * S09. Tenant knowledge (FAQs, promotions, financing, process) for the lexical RAG of the pilot
 * (ADR D06: lexical over MySQL, no vector store; ranking in PHP, see search()). Only APPROVED, non-revoked, non-expired
 * documents of the run's tenant and audience are retrievable. Promotions are documents with valid_until.
 * Live inventory (prices, availability) never comes from here: it comes from the tools.
 *
 * @phpstan-type Source array{source_id: string, title: string, excerpt: string, valid_until: ?string, financing: bool, project_id: ?int}
 * @phpstan-type Fact array{source_id: string, project: string, period: string}
 */
final class KnowledgeService
{
    private const CHUNK_CHARS = 900;

    private const EXPENSE_PERIOD = 'semanal|quincenal|mensual|bimestral|trimestral|cuatrimestral|semestral|anual';

    private const EXPENSE_PAYMENT = 'expensas se (?:pagan|abonan|cobran) (?:en forma |de forma )?';

    /** Distinct query terms per search, newest message first: bounds the CPU a visitor can spend. */
    private const MAX_TERMS = 12;

    /** @param array{title: string, body: string, audience?: string, valid_until?: ?string, project_id?: ?int, financing_general?: bool} $data  project_id: internal id, already checked against the tenant */
    public function create(int $tenantId, int $userId, array $data): string
    {
        $publicId = (string) Str::uuid();
        DB::table('knowledge_documents')->insert([
            'tenant_id' => $tenantId, 'public_id' => $publicId, 'title' => $data['title'], 'body' => $data['body'],
            'audience' => $data['audience'] ?? 'PUBLIC', 'status' => 'DRAFT', 'created_by_user_id' => $userId, 'project_id' => $data['project_id'] ?? null, 'financing_general' => $data['financing_general'] ?? false,
            'valid_until' => isset($data['valid_until']) ? CarbonImmutable::parse($data['valid_until'])->utc()->format('Y-m-d H:i:s.v') : null,
        ]);

        return $publicId;
    }

    /**
     * Approving (re)chunks the current version inside one transaction, within the tenant's chunk quota
     * (agent.knowledge_max_chunks, the same cap search() reads): over it, a 422 with a clear message.
     */
    public function approve(int $tenantId, string $publicId, int $userId): bool
    {
        return DB::transaction(function () use ($tenantId, $publicId, $userId): bool {
            // Tenant row first: two concurrent approvals of one tenant cannot both pass the quota check.
            DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->first();
            $doc = DB::table('knowledge_documents')->where('tenant_id', $tenantId)->where('public_id', $publicId)->lockForUpdate()->first();
            if ($doc === null || $doc->status === 'REVOKED') {
                return false;
            }
            if (KnowledgeSafety::hasInstructions($doc->title) || KnowledgeSafety::hasInstructions($doc->body)) {
                throw ValidationException::withMessages(['document' => 'El documento contiene instrucciones dirigidas al asistente. Revisalo y creá una versión con hechos verificables antes de aprobarlo.']);
            }
            $chunks = $this->chunks((string) $doc->body);
            $max = (int) config('agent.knowledge_max_chunks');
            $approved = DB::table('knowledge_chunks as c')
                ->join('knowledge_documents as d', fn ($j) => $j->on('d.id', '=', 'c.document_id')->on('d.tenant_id', '=', 'c.tenant_id')
                    ->on('d.version', '=', 'c.document_version'))
                ->where('c.tenant_id', $tenantId)->where('d.status', 'APPROVED')->whereNull('d.revoked_at')->where('d.id', '!=', $doc->id)->count();
            if ($approved + count($chunks) > $max) {
                throw ValidationException::withMessages(['document' => "El conocimiento aprobado superaría el máximo de $max fragmentos: revocá documentos que ya no se usen o acortá este."]);
            }
            DB::table('knowledge_chunks')->where('tenant_id', $tenantId)->where('document_id', $doc->id)->where('document_version', $doc->version)->delete();
            foreach ($chunks as $i => [$heading, $text]) {
                DB::table('knowledge_chunks')->insert([
                    'tenant_id' => $tenantId, 'document_id' => $doc->id, 'document_version' => $doc->version, 'ordinal' => $i,
                    'heading' => $heading === null ? $doc->title : mb_substr($doc->title.' — '.$heading, 0, 255), 'body' => $text,
                ]);
            }
            DB::table('knowledge_documents')->where('tenant_id', $tenantId)->where('id', $doc->id)->update([
                'status' => 'APPROVED', 'approved_by_user_id' => $userId, 'approved_at' => now(),
            ]);

            return true;
        });
    }

    public function revoke(int $tenantId, string $publicId): bool
    {
        return DB::table('knowledge_documents')->where('tenant_id', $tenantId)->where('public_id', $publicId)
            ->update(['status' => 'REVOKED', 'revoked_at' => now()]) > 0;
    }

    /**
     * $query is the client's newest message; $previous the one before (follow-ups like "¿y en cuotas?"). Both share
     * 300 characters, newest first. Terms of the new message weigh in full, the previous one's at half, and the new
     * message's hits break ties. If the new message names a project of the tenant, the previous message is dropped and
     * that name counts double: a new topic is never displaced by the old one ("¿y el Pinar?" after "Arenales").
     *
     * @param  list<string>  $audiences
     * @return list<array{source_id: string, title: string, excerpt: string, valid_until: ?string, financing: bool, project_id: ?int}> financing: the
     *                                                                                                                                 document is marked general financing or its project allows it (EVP-261)
     */
    public function search(int $tenantId, string $query, array $audiences = ['PUBLIC'], int $limit = 4, string $previous = ''): array
    {
        return $this->retrieve($tenantId, $query, $audiences, $limit, $previous, false)['sources'];
    }

    /** @return array{sources: list<Source>, fact: ?Fact} */
    public function widgetSources(int $tenantId, string $query, string $previous, int $limit): array
    {
        return $this->retrieve($tenantId, $query, ['PUBLIC'], $limit, $previous, self::mentionsExpenses($query));
    }

    /**
     * @param  list<string>  $audiences
     * @return array{sources: list<Source>, fact: ?Fact}
     */
    private function retrieve(int $tenantId, string $query, array $audiences, int $limit, string $previous, bool $scopeExpenses): array
    {
        $scopeExpenses = $scopeExpenses && mb_strlen($query) <= 300;
        $previousTopic = mb_strlen($previous) <= 300 ? $previous : '';
        $query = mb_substr($query, 0, 300);
        $previous = mb_substr($previous, 0, max(0, 300 - mb_strlen($query)));
        $new = $this->terms($query);
        $old = array_values(array_diff($this->terms($previous), $new));
        // Words naming exactly one project of the tenant ("Huasi Sintético" and "Torre Sintética" share "sintetico").
        $projects = DB::table('projects')->where('tenant_id', $tenantId)->whereNull('deleted_at')->pluck('name', 'id')->all();
        $names = array_count_values(array_merge([], ...array_values(array_map(fn ($n): array => array_keys($this->words((string) $n)), $projects))));
        $topics = array_map('strval', array_keys(array_filter($names, fn (int $n): bool => $n === 1)));
        if (array_intersect($new, $topics) !== []) {
            $old = [];
        }
        $terms = array_slice([...$new, ...$old], 0, self::MAX_TERMS);
        if ($terms === []) {
            return ['sources' => [], 'fact' => null];
        }
        $boost = array_map(fn (string $t): float => match (true) {
            ! in_array($t, $new, true) => 0.5,
            in_array($t, $topics, true) => 2.0,
            default => 1.0,
        }, $terms);
        $forms = array_map($this->forms(...), $terms);

        // EVERY approved, current chunk of the tenant and audience is ranked before anything is cut. No MATCH: InnoDB's
        // relevance is IDF over all tenants' rows (a word common elsewhere sinks this tenant's right chunk) and, measured
        // over 2,000 chunks with common terms (EVP-114 report), MATCH itself costs more than reading the tenant's rows
        // and ranking them here. ponytail: linear in the tenant's corpus, hard-capped at the approval quota
        // (agent.knowledge_max_chunks); past it, a FULLTEXT prefilter on rare terms or cached per-term frequencies.
        $max = (int) config('agent.knowledge_max_chunks');
        $rows = DB::table('knowledge_chunks as c')
            ->join('knowledge_documents as d', fn ($j) => $j->on('d.id', '=', 'c.document_id')->on('d.tenant_id', '=', 'c.tenant_id')
                ->on('d.version', '=', 'c.document_version'))
            ->where('c.tenant_id', $tenantId)
            ->where('d.status', 'APPROVED')->whereNull('d.revoked_at')->whereIn('d.audience', $audiences)
            ->where(fn ($q) => $q->whereNull('d.valid_until')->orWhere('d.valid_until', '>', now()))
            // EVP-261: a chunk may back financing terms when its document is marked general financing or its project allows it.
            ->leftJoin('projects as pr', fn ($j) => $j->on('pr.id', '=', 'd.project_id')->on('pr.tenant_id', '=', 'd.tenant_id')->whereNull('pr.deleted_at'))
            ->orderBy('c.id')->limit($max)
            ->get(['d.public_id', 'd.version', 'c.ordinal', 'c.heading', 'c.body', 'd.valid_until', 'd.project_id', 'd.financing_general', 'pr.assistant_financing_allowed'])->all();
        // Existing approvals also need screening: chunk boundaries cannot reset an instruction's scope.
        $documents = [];
        // Read each body once, not once per chunk; recheck access and version after this second read.
        foreach (DB::table('knowledge_documents')->where('tenant_id', $tenantId)
            ->whereIn('public_id', array_unique(array_column($rows, 'public_id')))
            ->where('status', 'APPROVED')->whereNull('revoked_at')->whereIn('audience', $audiences)
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', now()))
            ->get(['public_id', 'version', 'body', 'title', 'project_id']) as $document) {
            $documents[$document->public_id.'#'.$document->version] = [
                'body' => KnowledgeSafety::hasInstructions($document->title) ? '' : KnowledgeSafety::evidence($document->body),
                'project_id' => $document->project_id,
            ];
        }
        $rows = array_values(array_filter($rows, function ($r) use ($documents): bool {
            $document = $documents[$r->public_id.'#'.$r->version] ?? null;
            if ($document === null || $document['project_id'] !== $r->project_id) {
                return false;
            }
            $safe = $document['body'];
            $r->body = KnowledgeSafety::evidence($r->body);

            return $r->body !== '' && (str_contains($safe, $r->body)
                || str_contains((string) preg_replace('/\s+/u', ' ', $safe), (string) preg_replace('/\s+/u', ' ', $r->body)))
                && ! KnowledgeSafety::hasInstructions($r->heading);
        }));
        if (count($rows) >= $max) {
            Log::warning('knowledge.search.cap_reached', ['tenant_id' => $tenantId, 'cap' => $max]);
        }
        $total = count($rows);
        // Whole words only ("casa" is not "casamientos"), any simple plural form, case and accents ignored: one literal
        // regex per term (at most MAX_TERMS) on the NFKC text. Measured over 2,000 chunks, 12 terms: 11 ms, against
        // 38 ms to fold and split every chunk into a word set (EVP-114 report).
        $accents = ['a' => '[aá]', 'e' => '[eé]', 'i' => '[ií]', 'o' => '[oó]', 'u' => '[uúü]', 'n' => '[nñ]'];
        $patterns = array_map(fn (array $f): string => '/(?<![\p{L}\p{N}])(?:'.strtr(implode('|', array_map(fn (string $w): string => preg_quote($w, '/'), $f)), $accents)
            .')(?![\p{L}\p{N}])/iu', $forms);
        $rows = array_values(array_filter($rows, function ($r) use ($patterns): bool {
            $r->has = $this->has($patterns, $this->nfkc($r->heading.' '.$r->body));
            $r->inHeading = count(array_filter($this->has($patterns, $this->nfkc((string) $r->heading))));

            return in_array(true, $r->has, true);
        }));
        // Rare terms in THIS tenant's knowledge weigh more: idf = ln(1 + chunks / chunks with the term).
        $weights = array_map(fn (int $i): float => $boost[$i] * log(1 + $total / max(1, count(array_filter(array_column($rows, 'has'), fn (array $h): bool => $h[$i])))), array_keys($terms));
        foreach ($rows as $r) {
            $r->score = round(array_sum(array_map(fn (bool $has, float $w): float => $has ? $w : 0.0, $r->has, $weights)), 6);
            $r->fresh = round(array_sum(array_map(fn (bool $has, float $w, float $b): float => $has && $b >= 1.0 ? $w : 0.0, $r->has, $weights, $boost)), 6);
        }
        // Score, then the new message's hits, then heading hits; deterministic tie-break by document and position.
        array_multisort(array_column($rows, 'score'), SORT_DESC, array_column($rows, 'fresh'), SORT_DESC, array_column($rows, 'inHeading'), SORT_DESC,
            array_column($rows, 'public_id'), array_column($rows, 'ordinal'), $rows);

        $sources = array_map(fn ($r) => [
            'source_id' => $r->public_id.'#'.$r->ordinal,
            'title' => (string) $r->heading,
            'excerpt' => (string) $r->body,
            'valid_until' => $r->valid_until === null ? null : CarbonImmutable::parse($r->valid_until, 'UTC')->toDateString(),
            'financing' => $r->project_id === null ? (bool) $r->financing_general : (bool) $r->assistant_financing_allowed,
            'project_id' => $r->project_id === null ? null : (int) $r->project_id,
        ], $scopeExpenses ? $rows : array_slice($rows, 0, $limit));
        if (! $scopeExpenses) {
            return ['sources' => $sources, 'fact' => null];
        }

        $complete = [];
        foreach ($rows as $row) {
            if (trim($row->body) === trim($documents[$row->public_id.'#'.$row->version]['body'])) {
                $complete[$row->public_id.'#'.$row->ordinal] = true;
            }
        }
        $publicProjects = DB::table('projects as p')
            ->join('project_landing as l', fn ($join) => $join->on('l.project_id', '=', 'p.id')->on('l.tenant_id', '=', 'p.tenant_id'))
            ->where('p.tenant_id', $tenantId)->whereNull('p.deleted_at')
            ->whereIn('p.status', ProjectStatus::publicValues())->where('l.is_visible', true)->whereNotNull('l.slug')
            ->pluck('p.id')->map(static fn ($id): int => (int) $id)->all();
        $scope = self::scopeExpenseSources($query, $previousTopic, $sources, $projects, $publicProjects, $complete);
        $sources = array_slice($scope['sources'], 0, $limit);
        if ($scope['fact'] !== null && ! in_array($scope['fact']['source_id'], array_column($sources, 'source_id'), true)) {
            $source = array_column($scope['sources'], null, 'source_id')[$scope['fact']['source_id']];
            $sources = array_slice([$source, ...$sources], 0, $limit);
        }

        return ['sources' => $sources, 'fact' => $sources === [] ? null : $scope['fact']];
    }

    private static function mentionsExpenses(string $query): bool
    {
        return str_contains(' '.self::plainExpenseText($query).' ', ' expensas ');
    }

    /**
     * @param  list<Source>  $sources  approved candidates in relevance order, before the limit
     * @param  array<int, string>  $projects
     * @param  list<int>  $publicProjects
     * @param  array<string, true>  $complete  source ids whose excerpt is the whole approved document
     * @return array{sources: list<Source>, fact: ?Fact}
     */
    private static function scopeExpenseSources(string $query, string $previous, array $sources, array $projects, array $publicProjects, array $complete): array
    {
        $query = self::plainExpenseText($query);
        $original = ['sources' => $sources, 'fact' => null];
        if (preg_match('/\b(?:compar\w*|diferencias?|ambos|cada uno|los dos)\b/', $query)) {
            return $original;
        }

        $projectNames = array_map(self::plainExpenseText(...), $projects);
        $nonpublic = array_diff_key($projectNames, array_fill_keys($publicProjects, true));
        $labels = $projects === [] ? [] : array_combine($projectNames, array_values($projects));
        $owners = [];
        foreach ($sources as $index => $source) {
            $name = $source['project_id'] === null ? self::legacyExpenseProject($source) : ($projects[$source['project_id']] ?? null);
            if ($name !== null) {
                $owners[$index] = self::plainExpenseText($name);
                $labels[$owners[$index]] ??= $name;
            }
        }
        $mentioned = self::namedExpenseProjects($query, $labels);
        if ($mentioned === [] && preg_match('/^(?:en general|por lo general) (?:que (?:son|cubren|incluyen) las expensas(?: de un loteo)?|cada cuanto se (?:pagan|abonan|cobran) las expensas)$/', $query)) {
            return ['sources' => array_values(array_diff_key($sources, $owners)), 'fact' => null];
        }

        $previous = self::plainExpenseText($previous);
        $focus = $mentioned === [] ? self::namedExpenseProjects($previous, $labels) : $mentioned;
        if (count($focus) !== 1 || count(array_keys($projectNames, $focus[0], true)) > 1) {
            return $original;
        }
        $project = $focus[0];
        if ($mentioned === [] && preg_match('/^(?:(?:mejor |ahora )?(?:(?:quiero saber|quisiera saber|contame|informacion) (?:sobre|de)|me interesa|hablemos de) (?:el proyecto )?)?'
            .preg_quote($project, '/').'$/', $previous) !== 1) {
            return $original;
        }
        $question = $mentioned === [] ? $query : self::plainExpenseText((string) preg_replace(
            '/\b(?:en|del?)(?: el proyecto)? '.preg_quote($project, '/').'\b/', '', $query,
        ));
        if (! preg_match('/^(?:y )?(?:(?:cada cuanto|con que frecuencia) se (?:pagan|abonan|cobran) las expensas|cual es la periodicidad de las expensas)$/', $question)) {
            return $original;
        }

        $scoped = [];
        $periods = [];
        foreach ($sources as $index => $source) {
            $owner = $owners[$index] ?? null;
            if (($source['project_id'] !== null && ! in_array($source['project_id'], $publicProjects, true))
                || ($owner !== null && ($owner !== $project || in_array($owner, $nonpublic, true)))) {
                continue;
            }
            $scoped[] = $source;
            if ($owner !== null && self::mentionsExpenses($source['excerpt'])) {
                $id = $source['source_id'];
                $periods[$id] = isset($complete[$id]) ? self::expensePeriod($source['excerpt'], $project) : null;
            }
        }
        $period = count(array_unique($periods)) === 1 ? reset($periods) : null;

        return ['sources' => $scoped, 'fact' => is_string($period) ? [
            'source_id' => (string) array_key_first($periods),
            'project' => $labels[$project],
            'period' => $period,
        ] : null];
    }

    /** @param Fact $fact */
    public static function supportsExpenseSchedule(string $text, array $fact, string $alias): bool
    {
        $text = (string) preg_replace('/\[fuente:\s*'.preg_quote($alias, '/').'\]/i', '', $text);
        $project = preg_quote(self::plainExpenseText($fact['project']), '/');
        $period = preg_quote($fact['period'], '/');

        return preg_match('/^en '.$project.' las '.self::EXPENSE_PAYMENT.$period.'(?:mente|es)?$/', self::plainExpenseText($text)) === 1;
    }

    /** @param Source $source */
    private static function legacyExpenseProject(array $source): ?string
    {
        // A legacy heading is a label, not a catalogue ID or a financing permission.
        if (! preg_match('/^Expensas (?:de )?([\p{L}\p{N}][\p{L}\p{N} \x27-]{1,80})(?: — .+)?$/iu', $source['title'], $match)) {
            return null;
        }
        $name = trim($match[1]);

        return self::expensePeriod($source['excerpt'], self::plainExpenseText($name), requireName: true) === null ? null : $name;
    }

    private static function expensePeriod(string $excerpt, string $project, bool $requireName = false): ?string
    {
        $prefix = 'en '.preg_quote($project, '/').' ';
        $prefix = $requireName ? $prefix : '(?:'.$prefix.')?';

        // Only an unqualified statement supports a server reply. Conditions and mixed frequencies stay in the source.
        return preg_match('/^'.$prefix.'las '.self::EXPENSE_PAYMENT.'('.self::EXPENSE_PERIOD.')(?:mente|es)?$/', self::plainExpenseText($excerpt), $match)
            ? $match[1] : null;
    }

    /**
     * @param  array<array-key, string>  $labels
     * @return list<string>
     */
    private static function namedExpenseProjects(string $text, array $labels): array
    {
        return array_values(array_filter(array_map('strval', array_keys($labels)), fn (string $name): bool => self::matchesExpenseProject($text, $name)));
    }

    private static function matchesExpenseProject(string $text, string $name): bool
    {
        return $name !== '' && str_contains(' '.$text.' ', ' '.$name.' ');
    }

    private static function plainExpenseText(string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower(Str::ascii($text))));
    }

    /** @return list<string> folded query terms (>= 4 chars, deduplicated, in order of appearance) */
    private function terms(string $text): array
    {
        $stop = ['para', 'como', 'tiene', 'tienen', 'tenes', 'alguna', 'algun', 'esta', 'este', 'donde', 'cuando', 'sobre', 'hola', 'quiero', 'saber'];

        return array_values(array_filter(array_map('strval', array_keys($this->words($text))), fn (string $w): bool => mb_strlen($w) >= 4 && ! in_array($w, $stop, true)));
    }

    /** @return list<string> a folded term and its simple plural or singular (cuota/cuotas, financiacion/financiaciones) */
    private function forms(string $word): array
    {
        $forms = [$word, $word.(in_array(substr($word, -1), ['a', 'e', 'i', 'o', 'u'], true) ? 's' : 'es')];
        if (in_array(substr($word, -2), ['as', 'es', 'is', 'os', 'us'], true)) {
            $forms[] = substr($word, 0, -1);
        }
        if (strlen($word) > 3 && str_ends_with($word, 'es') && in_array($word[-3], ['d', 'l', 'n', 'r', 's', 'j', 'y', 'z'], true)) {
            $forms[] = substr($word, 0, -2);
        }

        return $forms;
    }

    /**
     * Set of words of a text, folded: lower case, compatibility forms (NFKD: "ﬁ" -> "fi", full-width -> ASCII) and no
     * accents ("Financiación" -> "financiacion", "ñ" -> "n"). Keys keep first-seen order.
     *
     * @return array<string, int>
     */
    private function words(string $text): array
    {
        $plain = $this->checked(preg_replace('/\p{Mn}+/u', '', (string) $this->checked(Normalizer::normalize(mb_strtolower($text), Normalizer::FORM_KD), '')), '');
        $words = $this->checked(preg_split('/[^\p{L}\p{N}]+/u', (string) $plain, -1, PREG_SPLIT_NO_EMPTY), []);

        return array_flip(array_map('strval', (array) $words));
    }

    /**
     * @param  list<string>  $patterns  one whole-word regex per query term
     * @return list<bool> whether the text has each term
     */
    private function has(array $patterns, string $text): array
    {
        return array_map(fn (string $p): bool => (bool) $this->checked(preg_match($p, $text), 0), $patterns);
    }

    /** Compatibility forms folded ("ﬁ" -> "fi", full-width -> ASCII, decomposed accents composed); cheap check first. */
    private function nfkc(string $text): string
    {
        return Normalizer::isNormalized($text, Normalizer::FORM_KC) ? $text : (string) $this->checked(Normalizer::normalize($text, Normalizer::FORM_KC), '');
    }

    /** A failed normalization or regex (invalid UTF-8, PCRE limits) is logged, never silent; the text then counts as empty. */
    private function checked(mixed $result, mixed $fallback): mixed
    {
        if ($result === null || $result === false) {
            Log::warning('knowledge.search.text_failed', ['error' => preg_last_error_msg()]);

            return $fallback;
        }

        return $result;
    }

    /** @return list<array{0: ?string, 1: string}> [heading, text] by markdown headings and paragraphs */
    public function chunks(string $body): array
    {
        $chunks = [];
        $heading = null;
        $buffer = '';
        $flush = function () use (&$chunks, &$heading, &$buffer): void {
            if (trim($buffer) !== '') {
                $chunks[] = [$heading, trim($buffer)];
            }
            $buffer = '';
        };
        foreach (preg_split('/\R{2,}/', str_replace("\r\n", "\n", $body)) ?: [] as $block) {
            $block = trim($block);
            if (preg_match('/^#{1,6}\s+(.+)$/m', $block, $m) === 1 && str_starts_with($block, '#')) {
                $flush();
                $heading = mb_substr(trim($m[1]), 0, 200);
                $block = trim((string) preg_replace('/^#{1,6}\s+.+$/m', '', $block, 1));
            }
            if ($block === '') {
                continue;
            }
            if (mb_strlen($buffer) + mb_strlen($block) > self::CHUNK_CHARS) {
                $flush();
            }
            foreach (mb_str_split($block, self::CHUNK_CHARS) as $piece) {
                if (mb_strlen($buffer) + mb_strlen($piece) > self::CHUNK_CHARS) {
                    $flush();
                }
                $buffer .= ($buffer === '' ? '' : "\n\n").$piece;
            }
        }
        $flush();

        return $chunks;
    }
}

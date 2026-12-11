<?php
declare(strict_types=1);

namespace Olap\Api;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Olap\Catalog\Catalog;
use Olap\Multi\ConnectionProvider;
use Olap\Multi\MultiOrgService;
use Olap\Query\DrillAcross;
use Olap\Query\DrillThrough;
use Olap\Query\MembersService;
use Olap\Query\Navigator;
use Olap\Query\OlapException;
use Olap\Query\QueryEngine;
use Olap\Query\Settings;
use InvalidArgumentException;
use PDO;
use PDOException;
use Throwable;

/**
 * The module's one entry point. The host app calls handle() with the decoded request and a permission callback, and
 * sends the returned envelope as JSON.
 *
 *   {"ok": true,  "data": {...}}
 *   {"ok": false, "error": {"code": "...", "message": "...", "fields": {...}}}
 *
 * The module never decides who may see what. For every request it asks $can(string $permission, array $context): bool,
 * and refuses with "forbidden" when the answer is anything but true (also when the callback throws: it fails closed).
 * Permissions asked: olap.view (every request), olap.group (any multi-organization app), olap.cube.{cube} (each cube
 * the request touches), olap.drill_through, olap.export, olap.refresh. The context holds action, mode, cube and scope.
 *
 * A host that wants the HTTP status of an envelope calls OlapApi::httpStatus($envelope).
 */
final class OlapApi
{
    private const ACTIONS = ['catalog', 'members', 'query', 'navigate', 'drill_through', 'drill_across', 'export_csv', 'refresh', 'status'];

    private ?QueryEngine $engine = null;
    private ?MultiOrgService $multi = null;
    private Settings $settings;

    /**
     * @param 'org'|'group' $mode org: one organization through $pdo. group: Super Admin, through the provider.
     * @param Closure(Throwable):void|null $logger receives unexpected errors so the host can log them; users never see them
     */
    public function __construct(
        private Catalog $catalog,
        private string $mode = 'org',
        private ?PDO $pdo = null,
        private ?ConnectionProvider $provider = null,
        ?Settings $settings = null,
        private ?Closure $logger = null,
    ) {
        $this->settings = $settings ?? new Settings();
        if (!in_array($mode, ['org', 'group'], true)) {
            throw new InvalidArgumentException("Mode must be 'org' or 'group'.");
        }
        if ($mode === 'org' && $pdo === null) {
            throw new InvalidArgumentException('Organization mode needs a database connection.');
        }
        if ($mode === 'group' && $provider === null) {
            throw new InvalidArgumentException('Group mode needs a ConnectionProvider.');
        }
        if ($mode === 'group') {
            $this->multi = new MultiOrgService($provider, $catalog, $this->settings);
        }
    }

    /** @param array<string,mixed> $envelope */
    public static function httpStatus(array $envelope): int
    {
        return ($envelope['ok'] ?? false) ? 200 : OlapException::statusFor((string) ($envelope['error']['code'] ?? 'internal_error'));
    }

    /**
     * @param array<string,mixed> $request the decoded JSON request
     * @param callable(string,array<string,mixed>):bool $can
     * @return array<string,mixed> the response envelope
     */
    public function handle(array $request, callable $can): array
    {
        try {
            $action = $request['action'] ?? null;
            if (!is_string($action) || !in_array($action, self::ACTIONS, true)) {
                throw new OlapException('validation_failed', 'Choose an action.', ['action' => 'Use one of: ' . implode(', ', self::ACTIONS) . '.']);
            }
            $allow = static function (string $permission, array $context = []) use ($can, $action): bool {
                try {
                    return $can($permission, $context + ['action' => $action]) === true;
                } catch (Throwable) {
                    return false; // fail closed
                }
            };
            $this->authorize($action, $request, $allow);
            return ['ok' => true, 'data' => $this->dispatch($action, $request, $allow)];
        } catch (OlapException $e) {
            return $e->toEnvelope();
        } catch (Throwable $e) {
            if ($this->logger !== null) {
                try {
                    ($this->logger)($e);
                } catch (Throwable) {
                    // a failing logger must not turn into a second error
                }
            }
            return (new OlapException('internal_error', 'Something went wrong. Try again, and tell your administrator if it keeps happening.'))->toEnvelope();
        }
    }

    // ------------------------------------------------------------------ permissions

    /** @param callable(string,array<string,mixed>):bool $allow */
    private function authorize(string $action, array $request, callable $allow): void
    {
        $context = ['mode' => $this->mode, 'scope' => $this->scopeOf($action, $request)];
        if (!$allow('olap.view', $context)) {
            throw self::forbidden();
        }
        if ($this->mode === 'group' && !$allow('olap.group', $context)) {
            throw self::forbidden();
        }
        foreach ($this->cubesOf($action, $request) as $cube) {
            if ($this->catalog->cube($cube) !== null && !$allow('olap.cube.' . $cube, $context + ['cube' => $cube])) {
                throw self::forbidden();
            }
        }
        $extra = ['drill_through' => 'olap.drill_through', 'export_csv' => 'olap.export', 'refresh' => 'olap.refresh'][$action] ?? null;
        if ($extra !== null && !$allow($extra, $context + ['cube' => $this->cubesOf($action, $request)[0] ?? null])) {
            throw self::forbidden();
        }
    }

    private static function forbidden(): OlapException
    {
        return new OlapException('forbidden', 'You do not have permission to do that.');
    }

    /** @return list<string> */
    private function cubesOf(string $action, array $request): array
    {
        $names = match ($action) {
            'query', 'members', 'drill_through' => [$request['cube'] ?? null],
            'navigate', 'export_csv' => [is_array($request['request'] ?? null) ? ($request['request']['cube'] ?? null) : null],
            'drill_across' => is_array($request['measures'] ?? null) ? array_keys($request['measures']) : [],
            default => [],
        };
        return array_values(array_filter($names, static fn($n): bool => is_string($n) && preg_match('/^[a-z][a-z0-9_]*$/', $n) === 1));
    }

    /** @return list<string>|null */
    private function scopeOf(string $action, array $request): ?array
    {
        $scope = $request['scope'] ?? (is_array($request['request'] ?? null) ? ($request['request']['scope'] ?? null) : null);
        $orgs = is_array($scope) ? ($scope['organizations'] ?? null) : null;
        return is_array($orgs) ? array_values(array_filter($orgs, 'is_string')) : null;
    }

    // ------------------------------------------------------------------ actions

    /** @param callable(string,array<string,mixed>):bool $allow */
    private function dispatch(string $action, array $request, callable $allow): array
    {
        return match ($action) {
            'catalog' => $this->catalogAction($request, $allow),
            'members' => $this->mode === 'group' ? $this->multi->members($request) : (new MembersService($this->engine()))->members($request),
            'query' => $this->runQuery($request),
            'navigate' => $this->navigate($request),
            'drill_through' => $this->orgOnly('Drill-through is only available inside one organization, because the rows hold customer names.', fn() => (new DrillThrough($this->engine()))->run($request)),
            'drill_across' => $this->orgOnly('Drill-across is only available inside one organization.', fn() => (new DrillAcross($this->engine()))->run($request)),
            'export_csv' => $this->exportCsv($request),
            'refresh' => $this->orgOnly('Refresh the data inside each organization. Super Admin only reads.', fn() => $this->refresh($request)),
            'status' => $this->status($request),
        };
    }

    /** @param callable():array<string,mixed> $fn */
    private function orgOnly(string $message, callable $fn): array
    {
        if ($this->mode === 'group') {
            throw new OlapException('not_available_in_group', $message, ['action' => 'Not available across organizations.']);
        }
        return $fn();
    }

    private function engine(): QueryEngine
    {
        return $this->engine ??= new QueryEngine($this->pdo, $this->catalog, $this->settings);
    }

    /** A query engine on any reachable organization, for lookups that need a connection (labels of breadcrumbs). */
    private function lookupEngine(): QueryEngine
    {
        if ($this->mode === 'org') {
            return $this->engine();
        }
        foreach ($this->provider->organizations() as $o) {
            try {
                return new QueryEngine($this->provider->connect($o['slug']), $this->catalog, $this->settings);
            } catch (Throwable) {
                continue;
            }
        }
        throw new OlapException('all_sources_unavailable', 'No organization could be reached. Try again in a moment.');
    }

    /** @param array<string,mixed> $request */
    private function runQuery(array $request): array
    {
        return $this->mode === 'group' ? $this->multi->query($request) : $this->engine()->query($request);
    }

    /** @param array<string,mixed> $request */
    private function navigate(array $request): array
    {
        $this->onlyKeys($request, ['action', 'op', 'request', 'target']);
        return (new Navigator($this->lookupEngine(), $this->mode === 'group'))->navigate($request);
    }

    /**
     * @param array<string,mixed> $request
     * @param callable(string,array<string,mixed>):bool $allow
     */
    private function catalogAction(array $request, callable $allow): array
    {
        $this->onlyKeys($request, ['action']);
        $catalog = $this->mode === 'group' ? $this->catalog->groupView() : $this->catalog;
        return CatalogPresenter::present(
            $catalog,
            $this->mode,
            $this->settings,
            fn(string $cube): bool => $allow('olap.cube.' . $cube, ['mode' => $this->mode, 'cube' => $cube]),
            $this->mode === 'group' ? $this->multi->organizations() : null
        );
    }

    /** @param array<string,mixed> $request */
    private function exportCsv(array $request): array
    {
        $this->onlyKeys($request, ['action', 'request']);
        $inner = $request['request'] ?? null;
        if (!is_array($inner)) {
            throw new OlapException('validation_failed', 'Send the query to export.', ['request' => 'The query is required.']);
        }
        $data = $this->runQuery($inner);
        if ($data['meta']['truncated'] || count($data['axes']['rows']['members']) > $this->settings->get('csv_max_rows')) {
            throw new OlapException('export_too_large', 'The result is too large to export in full. Add a filter or use fewer levels.', ['request' => 'Too many rows to export.']);
        }
        $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d');
        return [
            'filename' => 'olap-' . ($this->mode === 'group' ? 'group-' : '') . $data['cube'] . '-' . $today . '.csv',
            'mime' => 'text/csv; charset=utf-8',
            'content' => CsvExporter::fromResult($data),
        ];
    }

    /** @param array<string,mixed> $request */
    private function refresh(array $request): array
    {
        $this->onlyKeys($request, ['action']);
        try {
            $json = $this->pdo->query('SELECT ' . $this->catalog->schema() . '.refresh_all()')->fetchColumn();
        } catch (PDOException $e) {
            if ((string) $e->getCode() === '55P03') {
                throw new OlapException('refresh_in_progress', 'A refresh is already running. Try again in a moment.', [], $e);
            }
            throw new OlapException('internal_error', 'The refresh could not be run.', [], $e);
        }
        $r = json_decode((string) $json, true, 512, JSON_THROW_ON_ERROR);
        return [
            'refreshed_at' => self::iso((string) $r['refreshed_at']),
            'duration_ms' => (int) $r['duration_ms'],
            'status' => (string) $r['status'],
            'objects' => $r['objects'],
        ];
    }

    /** @param array<string,mixed> $request */
    private function status(array $request): array
    {
        $this->onlyKeys($request, ['action', 'scope']);
        if ($this->mode === 'group') {
            $slugs = $this->scopeOf('status', $request) ?? array_column($this->multi->organizations(), 'slug');
            $sources = $this->multi->status($slugs);
            $asOfs = array_filter(array_column($sources, 'as_of'));
            return ['as_of' => $asOfs === [] ? null : min($asOfs), 'sources' => $sources];
        }
        $engine = $this->engine();
        $rows = $engine->readOnly(fn(): array => $engine->fetch(
            'SELECT object_name, kind, refreshed_at, row_count, duration_ms, status FROM ' . $this->catalog->schema() . '.v_refresh_status',
            []
        ));
        return [
            'as_of' => $engine->readOnly(fn(): ?string => $engine->asOf()),
            'objects' => array_map(static fn(array $r): array => [
                'name' => $r['object_name'], 'kind' => $r['kind'], 'refreshed_at' => self::iso((string) $r['refreshed_at']),
                'rows' => $r['row_count'] === null ? null : (int) $r['row_count'], 'duration_ms' => $r['duration_ms'] === null ? null : (int) $r['duration_ms'], 'status' => $r['status'],
            ], $rows),
        ];
    }

    /** @param list<string> $allowed */
    private function onlyKeys(array $request, array $allowed): void
    {
        foreach (array_keys($request) as $key) {
            if (!in_array($key, $allowed, true)) {
                throw new OlapException('validation_failed', 'The request has a field this action does not take.', [(string) $key => 'This field is not part of the request.']);
            }
        }
    }

    private static function iso(string $timestamp): string
    {
        return (new DateTimeImmutable($timestamp))->setTimezone(new DateTimeZone('Asia/Manila'))->format('Y-m-d\TH:i:sP');
    }
}

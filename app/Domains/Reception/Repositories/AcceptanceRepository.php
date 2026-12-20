<?php

namespace App\Domains\Reception\Repositories;

use App\Domains\Shared\Traits\FiltersByDateRange;
use App\Domains\Shared\Traits\LogsUserActivity;
use App\Domains\Laboratory\Enums\TestType;
use App\Domains\Reception\Enums\AcceptanceItemStateStatus;
use App\Domains\Reception\Enums\AcceptanceStatus;
use App\Domains\Reception\Models\Acceptance;
use App\Domains\Reception\Models\AcceptanceItem;
use App\Domains\Reception\Models\AcceptanceItemState;
use App\Domains\Reception\Models\Patient;
use App\Domains\Reception\Traits\ExtractsTagFilterIds;
use App\Domains\Shared\Helpers\MoneySql;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

// Added for type hinting
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AcceptanceRepository
{
    use LogsUserActivity, FiltersByDateRange, ExtractsTagFilterIds;

    // Define constants for filter and sort keys for better maintainability
    private const FILTER_SEARCH = 'search';
    private const FILTER_STATUS = 'status';
    private const FILTER_REFERRER_ID = 'referrer_id';
    private const FILTER_PATIENT_ID = 'patient_id';

    private const SORT_FIELD = 'field';
    private const SORT_DIRECTION = 'sort'; // 'sort' seems to be the key used in the original code for direction

    /**
     * Eager-load the acceptance's reportable (non-reportless) items together with
     * their reports, for publish-time validation.
     */
    public function loadReportableItemsWithReports(Acceptance $acceptance): void
    {
        $acceptance->load([
            'acceptanceItems' => function ($q) {
                $q->where('reportless', false)
                    ->with('report');
            },
        ]);
    }

    /**
     * Base subquery for the acceptance_items → method_tests → methods join used in report-date calculations.
     * Acceptances in a project don't follow TAT, so they have no report date (NULL).
     */
    private function reportDateSubquery(): \Illuminate\Database\Query\Builder
    {
        return DB::table('acceptance_items')
            ->join('method_tests', 'method_tests.id', '=', 'acceptance_items.method_test_id')
            ->join('methods', 'methods.id', '=', 'method_tests.method_id')
            ->whereNull('acceptance_items.deleted_at')
            ->whereColumn('acceptance_items.acceptance_id', 'acceptances.id')
            ->whereNull('acceptances.project_id');
    }

    /**
     * Get the raw SQL expression for calculating payable amount.
     * Uses COALESCE to handle cases where the acceptance has no items.
     */
    private function getPayableAmountSql(): string
    {
        return 'COALESCE((SELECT SUM('.MoneySql::net('acceptance_items').') FROM acceptance_items WHERE acceptances.id = acceptance_items.acceptance_id AND acceptance_items.deleted_at IS NULL), 0)';
    }

    public function listAcceptances(array $queryData): LengthAwarePaginator
    {
        $query = $this->buildAcceptancesQuery($queryData);

        return $query->paginate($queryData['pageSize'] ?? 10);
    }

    public function exportAcceptances(array $queryData): Collection
    {
        $acceptances = $this->buildAcceptancesQuery($queryData)->get();
        $acceptances->loadMissing([
            'acceptanceItems.methodTest.test',
            'acceptanceItems.panelTest',
        ]);
        return $acceptances;
    }

    private function buildAcceptancesQuery(array $queryData): Builder
    {
        $query = Acceptance::query()
            ->withCount('acceptanceItems')
            ->with('tags:id,name,color')
            ->with('samples:samples.id,barcode')
            ->withSum('payments', 'price')
            ->withAggregate('referrer', 'fullName')
            ->withAggregate('patient', 'fullName')
            ->withAggregate('patient', 'idNo')
            ->selectRaw("({$this->getPayableAmountSql()}) as payable_amount")
            ->addSelect([
                'report_date' => $this->reportDateSubquery()->selectRaw('MAX(DATE_ADD(acceptance_items.created_at, INTERVAL methods.turnaround_time + 2 * FLOOR((methods.turnaround_time + WEEKDAY(acceptance_items.created_at)) / 5) DAY))'),
                'published_at' => DB::table('reports')
                    ->join('acceptance_items', 'acceptance_items.id', '=', 'reports.acceptance_item_id')
                    ->selectRaw('MAX(reports.published_at)')
                    ->whereColumn('acceptance_items.acceptance_id', 'acceptances.id')
                    ->whereNull('acceptance_items.deleted_at'),
            ]);

        if (isset($queryData['filters'])) {
            $this->applyFilters($query, $queryData['filters']);
        }

        if (isset($queryData['sort'])) {
            $query->orderBy(
                $queryData['sort'][self::SORT_FIELD] ?? 'acceptances.id',
                $queryData['sort'][self::SORT_DIRECTION] ?? 'desc'
            );
        } else {
            $query->orderBy('acceptances.id', 'desc');
        }

        return $query;
    }

    public function getReported(int|string $referrerId, mixed $date = null): Collection
    {
        $carbonDate = Carbon::parse($date);
        $dateRange = [
            $carbonDate->startOfMonth()->startOfDay(),
            $carbonDate->copy()->endOfMonth()->endOfDay(),
        ];

        $reportDateSubquery = $this->reportDateSubquery()
            ->selectRaw('MAX(DATE_ADD(acceptance_items.created_at, INTERVAL methods.turnaround_time + 2 * FLOOR((methods.turnaround_time + WEEKDAY(acceptance_items.created_at)) / 5) DAY))');

        return Acceptance::query()
            ->with([
                'acceptanceItems.test',
                'samples:samples.id,barcode',
                'invoice' => function ($query) {
                    $query->addSelect([
                            'id',
                            'created_at',
                            DB::raw('CONCAT(
                    DATE_FORMAT(created_at, "%Y-%m"),
                    "/",
                    (SELECT COUNT(*)
                     FROM invoices i2
                     WHERE i2.id <= invoices.id
                     AND YEAR(i2.created_at) = YEAR(invoices.created_at)
                    )
                ) AS invoice_no')
                        ]
                    );
                }
            ])
            ->withAggregate('patient', 'fullName')
            ->withAggregate('patient', 'idNo')
            ->selectRaw("({$this->getPayableAmountSql()}) as payable_amount")
            ->addSelect(['report_date' => $reportDateSubquery])
            ->where(function ($q) use ($dateRange, $reportDateSubquery) {
                $q->whereBetween(DB::raw("({$reportDateSubquery->toSql()})"), $dateRange)
                    ->orWhere(function ($q) use ($dateRange) {
                        $q->whereBetween('created_at', $dateRange)
                            ->where("status", AcceptanceStatus::REPORTED);
                    })
                    // No report date to go by in a project: use the registration date.
                    ->orWhere(fn ($q) => $q->whereBetween('created_at', $dateRange)->whereNotNull('project_id'));
            })
            ->where("referrer_id", $referrerId)
            ->whereRelation("invoice", "statement_id", "=", null)
            ->get();
    }

    public function createAcceptance(array $acceptanceData): Acceptance
    {
        $acceptance = Acceptance::create($acceptanceData);
        $this->logCreated($acceptance);
        return $acceptance;
    }

    public function updateAcceptance(Acceptance $acceptance, array $acceptanceData): Acceptance
    {
        $acceptance->fill($acceptanceData);
        if ($acceptance->isDirty()) {
            $acceptance->save();
            $this->logUpdated($acceptance);
        }
        return $acceptance;
    }

    public function getAcceptanceById(int $id): ?Acceptance // Added type hint for $id
    {
        return Acceptance::find($id);
    }

    /**
     * Get an acceptance by ID or fail.
     */
    public function getAcceptanceByIdOrFail(int $id): Acceptance
    {
        return Acceptance::findOrFail($id);
    }

    /**
     * Soft-delete an acceptance together with everything hanging off it.
     *
     * The cascade is done by hand because a soft delete fires no database
     * cascade: items and their states would otherwise stay live and keep showing
     * up in the lab worklists. Every row is stamped with the acceptance's own
     * deleted_at, which is what restoreAcceptance() keys off so that items
     * deleted earlier, on their own, stay deleted.
     */
    public function deleteAcceptance(Acceptance $acceptance): void
    {
        DB::transaction(function () use ($acceptance) {
            // Only the rows that are still live: anything already deleted was not
            // taken down by this delete and must not come back with it.
            $itemIds = $acceptance->acceptanceItems()->pluck('acceptance_items.id')->all();
            $stateIds = AcceptanceItemState::query()
                ->whereIn('acceptance_item_id', $itemIds)
                ->pluck('id')
                ->all();

            $acceptance->delete();
            $deletedAt = $acceptance->deleted_at;

            AcceptanceItemState::query()->whereKey($stateIds)->update(['deleted_at' => $deletedAt]);
            AcceptanceItem::query()->whereKey($itemIds)->update(['deleted_at' => $deletedAt]);

            $acceptance->restore_point = [
                'acceptance_items' => $itemIds,
                'acceptance_item_states' => $stateIds,
            ];
            $acceptance->save();
        });

        $this->logDeleted($acceptance);
    }

    /**
     * Bring a soft-deleted acceptance back, along with the items and item states
     * its delete recorded in the restore point.
     */
    public function restoreAcceptance(Acceptance $acceptance): void
    {
        DB::transaction(function () use ($acceptance) {
            $restorePoint = $acceptance->restore_point ?? [];

            AcceptanceItemState::onlyTrashed()
                ->whereKey($restorePoint['acceptance_item_states'] ?? [])
                ->restore();

            AcceptanceItem::onlyTrashed()
                ->whereKey($restorePoint['acceptance_items'] ?? [])
                ->restore();

            $acceptance->restore_point = null;
            $acceptance->restore();
        });

        $this->logUpdated($acceptance);
    }

    /**
     * The trashed-acceptances listing. Counts and aggregates deliberately reach
     * through the soft deletes — a deleted acceptance's items are deleted too,
     * and a row showing "0 tests" would be useless when deciding what to restore.
     */
    public function listDeletedAcceptances(array $queryData): LengthAwarePaginator
    {
        $query = Acceptance::onlyTrashed()
            ->withCount(['acceptanceItems' => fn ($q) => $q->withTrashed()])
            ->withAggregate('patient', 'fullName')
            ->withAggregate('patient', 'idNo')
            ->withAggregate('referrer', 'fullName');

        if (isset($queryData['filters'])) {
            $this->applyFilters($query, $queryData['filters']);
        }

        return $query->orderByDesc('acceptances.deleted_at')
            ->paginate($queryData['pageSize'] ?? 10);
    }

    public function listSampleCollection(array $queryData, float $minAllowablePaymentPercentage): LengthAwarePaginator
    {
        // Disable ONLY_FULL_GROUP_BY for this query
        DB::statement('SET SESSION sql_mode=(SELECT REPLACE(@@sql_mode,"ONLY_FULL_GROUP_BY",""))');

        $query = Acceptance::query()
            ->withSum('acceptanceItems as acceptance_items_sum_price', 'price')
            ->withSum('acceptanceItems as acceptance_items_sum_discount', 'discount')
            ->withSum('payments as payments_sum_price', 'price')
            ->withAggregate('invoice', 'discount')
            ->withAggregate('patient', 'fullName')
            ->withAggregate('patient', 'idNo')
            ->whereHas('acceptanceItems', function (Builder $itemQuery) {
                $itemQuery->where('sampleless', false);
                // Use whereRaw to properly reference the table columns in the subquery context
                $itemQuery->whereRaw('(select count(*) from `samples`
                    inner join `acceptance_item_samples` on `samples`.`id` = `acceptance_item_samples`.`sample_id`
                    where `acceptance_items`.`id` = `acceptance_item_samples`.`acceptance_item_id`
                    and `acceptance_item_samples`.`active` = 1
                    and `acceptance_items`.`deleted_at` IS NULL
                ) < `acceptance_items`.`no_sample`');
            })
            ->selectRaw("({$this->getPayableAmountSql()}) as payable_amount")
            ->groupBy('acceptances.id')
            ->havingRaw('acceptances.referrer_id IS NOT NULL')
            ->orHavingRaw("COALESCE(payments_sum_price + invoice_discount, 0) >= ((payable_amount) * ? / 100)", [$minAllowablePaymentPercentage]);
        if (isset($queryData['filters'])) {
            $this->applyFilters($query, $queryData['filters']);
        }

        if (isset($queryData['sort'])) {
            $query->orderBy(
                $queryData['sort'][self::SORT_FIELD] ?? 'acceptances.id',
                $queryData['sort'][self::SORT_DIRECTION] ?? 'desc'
            );
        } else {
            $query->orderBy('acceptances.id', 'desc');
        }

        $result = $query->paginate($queryData['pageSize'] ?? 10);
        DB::statement('SET SESSION sql_mode=(SELECT @@global.sql_mode)');

        return $result;
    }

    /**
     * Count published tests for an acceptance.
     */
    public function countPublishedTests(Acceptance $acceptance): int
    {
        return $acceptance->acceptanceItems() // Assuming 'acceptanceItems' is the relationship method
        ->whereHas('report', function (Builder $q) { // Assuming 'report' is the relationship method
            $q->whereNotNull('published_at');
        })
            ->count();
    }

    /**
     * Count reportable items whose report has been approved (published or not).
     * Used to decide when an acceptance is done with the lab and only waiting on
     * finance.
     */
    public function countApprovedReportableTests(Acceptance $acceptance): int
    {
        return $acceptance->acceptanceItems()
            ->where('reportless', false)
            ->whereHas('report', function (Builder $q) {
                $q->whereNotNull('approved_at');
            })
            ->count();
    }


    /**
     * Count published tests for an acceptance.
     */
    public function countStartedAcceptanceItems(Acceptance $acceptance): int
    {
        return $acceptance->acceptanceItems() // Assuming 'acceptanceItems' is the relationship method
        ->whereHas('acceptanceItemStates', function ($query) {
            $query->whereNot("status", AcceptanceItemStateStatus::WAITING);
        })
            ->count();
    }

    /**
     * Count items whose sample has been collected — i.e. that already carry at
     * least one workflow state, regardless of how far it has progressed. The
     * first state is only ever created once a sample exists (at collection for
     * auto-approved samplers and pooling, at QC approval otherwise), so this is
     * the marker for "collected but the lab has not picked it up yet".
     */
    public function countCollectedAcceptanceItems(Acceptance $acceptance): int
    {
        return $acceptance->acceptanceItems()
            ->whereHas('acceptanceItemStates')
            ->count();
    }

    /**
     * Count reportable tests for an acceptance.
     * A test is reportable if it's not marked as reportless.
     */
    public function countReportableTests(Acceptance $acceptance): int
    {
        return $acceptance->acceptanceItems()
            ->where('reportless', false)
            ->count();
    }

    /**
     * Count items on the acceptance that still require a sample to be collected.
     * Sampleless items (services, shared-sample items) need none — and because
     * sampleless implies reportless, an acceptance with zero samplable items has
     * nothing to collect or report.
     */
    public function countSamplableItems(Acceptance $acceptance): int
    {
        return $acceptance->acceptanceItems()
            ->where('sampleless', false)
            ->count();
    }

    /**
     * @param  Builder<\App\Domains\Reception\Models\Acceptance>  $query
     */
    protected function applyFilters(Builder $query, array $filters): void
    {
        if (isset($filters[self::FILTER_SEARCH])) {
            // Assuming Acceptance model has a 'scopeSearch'
            $query->search($filters[self::FILTER_SEARCH]);
        }
        if (isset($filters[self::FILTER_STATUS]) && !empty($filters[self::FILTER_STATUS])) {
            $statuses = (array) $filters[self::FILTER_STATUS];
            $query->whereIn('acceptances.status', $statuses);
        }
        if (!empty($filters['priority'])) {
            $query->where('acceptances.priority', $filters['priority']);
        }
        if (isset($filters[self::FILTER_REFERRER_ID])) {
            $query->where('acceptances.referrer_id', $filters[self::FILTER_REFERRER_ID]); // Qualify column name
        }
        if (isset($filters["referrer"]["id"])) {
            $query->where('acceptances.referrer_id', $filters["referrer"]["id"]); // Qualify column name
        }
        if (!empty($filters['project_id'])) {
            $query->where('acceptances.project_id', $filters['project_id']);
        }
        if (isset($filters[self::FILTER_PATIENT_ID])) {
            $query->where('acceptances.patient_id', $filters[self::FILTER_PATIENT_ID]); // Qualify column name
        }

        $tagIds = $this->extractTagFilterIds($filters);
        if ($tagIds) {
            $query->whereHas('tags', fn($tagQuery) => $tagQuery->whereIn('tags.id', $tagIds));
        }

        // A test, panel or service: a panel is matched by the items ordered under it
        // (panel_id), a test or service by the test its items run.
        $testIds = $this->extractTestFilterIds($filters);
        if ($testIds) {
            $query->whereHas('acceptanceItems', fn(Builder $itemQuery) => $itemQuery->where(
                fn(Builder $q) => $q->whereIn('acceptance_items.panel_id', $testIds)
                    ->orWhereHas('methodTest', fn(Builder $mt) => $mt->whereIn('method_tests.test_id', $testIds))
            ));
        }

        if (!empty($filters['waiting_for_pooling'])) {
            $query->where('acceptances.waiting_for_pooling', true);
        }

        if (isset($filters['out_patient']) && $filters['out_patient'] !== '') {
            $query->where('acceptances.out_patient', (bool) $filters['out_patient']);
        }

        if (!empty($filters['how_found_us'])) {
            $query->whereIn('acceptances.how_found_us', (array) $filters['how_found_us']);
        }

        $this->applyDateFilter($query, $filters, 'acceptances.created_at');

        if (!empty($filters['report_date_from']) || !empty($filters['report_date_to'])) {
            $subSql = '(' . $this->reportDateSubquery()
                ->selectRaw('MAX(DATE_ADD(acceptance_items.created_at, INTERVAL methods.turnaround_time + 2 * FLOOR((methods.turnaround_time + WEEKDAY(acceptance_items.created_at)) / 5) DAY))')
                ->toSql() . ')';

            if (!empty($filters['report_date_from'])) {
                $from = Carbon::parse($filters['report_date_from'])->startOfDay();
                $query->whereRaw("$subSql >= ?", [$from]);
            }
            if (!empty($filters['report_date_to'])) {
                $to = Carbon::parse($filters['report_date_to'])->endOfDay();
                $query->whereRaw("$subSql <= ?", [$to]);
            }
        }

        if (!empty($filters['published_at_from']) || !empty($filters['published_at_to'])) {
            $publishedSubSql = '(' . DB::table('reports')
                ->join('acceptance_items', 'acceptance_items.id', '=', 'reports.acceptance_item_id')
                ->whereColumn('acceptance_items.acceptance_id', 'acceptances.id')
                ->whereNull('acceptance_items.deleted_at')
                ->selectRaw('MAX(reports.published_at)')
                ->toSql() . ')';

            if (!empty($filters['published_at_from'])) {
                $from = Carbon::parse($filters['published_at_from'])->startOfDay();
                $query->whereRaw("$publishedSubSql >= ?", [$from]);
            }
            if (!empty($filters['published_at_to'])) {
                $to = Carbon::parse($filters['published_at_to'])->endOfDay();
                $query->whereRaw("$publishedSubSql <= ?", [$to]);
            }
        }
    }

    /**
     * The picker sends selected tests as {id, name} objects; plain ids are accepted too.
     *
     * @return list<int>
     */
    private function extractTestFilterIds(array $filters): array
    {
        return collect((array) ($filters['tests'] ?? []))
            ->map(fn($test) => is_array($test) ? ($test['id'] ?? null) : $test)
            ->filter(fn($id) => is_numeric($id))
            ->map(fn($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    public function getPendingAcceptance(Patient $patient): ?Acceptance
    {
        return Acceptance::query()
            ->where('patient_id', $patient->id)
            ->where('status', AcceptanceStatus::PENDING)
            ->first();
    }

    /**
     * Fetch a patient's acceptances for a given referrer, with the test/method
     * relations needed to describe each acceptance item. When $poolingOnly is set,
     * restrict to POOLING acceptances; otherwise exclude already-REPORTED ones.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, Acceptance>
     */
    public function getForPatientAndReferrer(int $patientId, ?int $referrerId, bool $poolingOnly): \Illuminate\Database\Eloquent\Collection
    {
        return Acceptance::query()
            ->where('patient_id', $patientId)
            ->where('referrer_id', $referrerId)
            ->when($poolingOnly, function (Builder $query) {
                $query->where('status', AcceptanceStatus::POOLING);
            }, function (Builder $query) {
                $query->whereNot('status', AcceptanceStatus::REPORTED);
            })
            ->with([
                'acceptanceItems.methodTest.method.test',
                'acceptanceItems.methodTest.method.barcodeGroup',
            ])
            ->orderBy('created_at', 'desc')
            ->get();
    }

    /**
     * Group acceptance items by test type.
     *
     * @param array $acceptanceItemsData Array of acceptance item data (e.g., from a request).
     * If these are Eloquent models, ensure necessary relations are loaded.
     */
    public function groupItemsByTestType(array $acceptanceItemsData): Collection
    {
        return collect($acceptanceItemsData)
            ->map(function ($defaultItem) {
                $item = [...$defaultItem];

                if (count($item["method_test"]["test"]["referrer_tests"] ?? [])) {
                    if ($item["method_test"]["test"]["type"] == TestType::PANEL->value) {
                        $panel = $item["method_test"]["test"];
                        $item["method_test"]["test"] = [
                            ...$item["method_test"]["test"],
                            "price_type" => $panel["referrer_tests"][0]["price_type"],
                            "price" => $panel["referrer_tests"][0]["price"],
                            "extra" => $panel["referrer_tests"][0]["extra"],
                            "referrer_price_type" => $panel["referrer_tests"][0]["price_type"],
                            "referrer_price" => $panel["referrer_tests"][0]["price"],
                            "referrer_extra" => $panel["referrer_tests"][0]["extra"]
                        ];
                    } else {
                        $referrerTestMethodsIds = Arr::pluck($item["method_test"]["test"]["referrer_tests"][0]["methods"], 'method_id');
                        $item["methodTest"]["test"] = [
                            ...$item["method_test"]["test"],
                            "method_tests" => Arr::map($item["method_test"]["test"]["method_tests"], function ($methodTest) use ($referrerTestMethodsIds, $item) {
                                if (in_array($methodTest["method_id"], $referrerTestMethodsIds)) {
                                    $referrerTestMethod = Arr::where($item["method_test"]["test"]["referrer_tests"][0]["methods"], fn($method) => $method["method_id"] == $methodTest["method_id"]);
                                    if (count($referrerTestMethod)) {
                                        $method = Arr::first($referrerTestMethod);
                                        $methodTest["method"] = [
                                            ...$methodTest["method"],
                                            "extra" => $method["extra"] ?? [],
                                            "price" => $method["price"],
                                            "price_type" => $method["price_type"],
                                            "referrer_extra" => $method["extra"] ?? [],
                                            "referrer_price" => $method["price"],
                                            "referrer_price_type" => $method["price_type"],

                                        ];
                                    }
                                }
                                return $methodTest;
                            })
                        ];
                        if (in_array($item["method_test"]["method_id"], $referrerTestMethodsIds)) {
                            $referrerTestMethod = Arr::where($item["method_test"]["test"]["referrer_tests"][0]["methods"], fn($method) => $method["method_id"] == $item["method_test"]["method_id"]);
                            $method = Arr::first($referrerTestMethod);
                            $item["method_test"]["method"] = [
                                ...$item["method_test"]["method"],
                                "extra" => $method["extra"] ?? [],
                                "price" => $method["price"],
                                "price_type" => $method["price_type"],
                                "referrer_extra" => $method["extra"] ?? [],
                                "referrer_price" => $method["price"],
                                "referrer_price_type" => $method["price_type"],
                            ];
                        }
                    }
                }
                return $item;
            })
            ->groupBy(function ($item): string {
                // Accessing nested properties. Ensure 'method_test' and 'test' are loaded if $item is a model,
                // or that the array structure is as expected.
                return $item['method_test']['test']['type'] instanceof TestType
                    ? $item['method_test']['test']['type']->value
                    : (string) $item['method_test']['test']['type'];
            })
            ->map(function (Collection $items, string $type) { // Type hint $items as Collection
                if ($type === TestType::TEST->value || $type === TestType::SERVICE->value) {
                    return $items->map(function ($acceptanceItem) {
                        $customParameters = (object)($acceptanceItem['customParameters'] ?? []);
                        $acceptanceItem = (object)$acceptanceItem;
                        $acceptanceItem->samples = $customParameters->samples ?? [];
                        $acceptanceItem->discounts = $customParameters->discounts ?? [];
                        $acceptanceItem->details = $customParameters->details ?? "";
                        return $acceptanceItem;
                    });
                }
                // Assumes PANEL type is the only other possibility based on original logic
                return $this->processPanelItems($items); // Renamed for clarity
            });
    }

    /**
     * Process items belonging to a panel, grouping them by their parent test_id.
     */
    private function processPanelItems(Collection $items): array // Renamed from processItemsAsPanel
    {
        return $items
            ->groupBy('panel_id') // Group by the panel's main test ID
            ->map(function (Collection $panelItems) { // Type hint $panelItems as Collection
                $firstItem = $panelItems->first();
                $panel = $firstItem['method_test']['test'];
                // Ensure 'method_test' and 'test' are available in the structure of $firstItem
                return [
                    // 'panel' should represent the panel itself, not just one of its items' test
                    'id' => $firstItem["panel_id"],
                    'panel' => $panel, // This assumes the 'test' here is the panel definition
                    'acceptanceItems' => $panelItems->map(fn($item) => [...$item, "samples" => $item["customParameters"]["samples"] ?? [], "discounts" => $item["customParameters"]["discounts"] ?? [], "details" => $item["customParameters"]["details"] ?? ""]),
                    'price' => $panelItems->sum('price'),
                    'discount' => $panelItems->sum('discount'),
                    'sampleless' => $panelItems->every('sampleless', true),
                    'reportless' => $panelItems->every('reportless', true),
                ];
            })
            ->values() // Reset keys to a simple indexed array
            ->all();
    }

    /**
     * Get total number of acceptances within a given date range.
     *
     * @param array $dateRange ['start_date', 'end_date']
     */
    public function getTotalAcceptancesForDateRange(array $dateRange): int
    {
        // Basic validation for dateRange might be useful here or in the calling service
        return Acceptance::whereBetween('created_at', $dateRange)->count();
    }

    /**
     * Get total number of acceptances that are fully paid and awaiting sampling for at least one test item.
     */
    public function getTotalWaitingForSampling(): int
    {
        return Acceptance::query()
            ->whereNotIn('status', [AcceptanceStatus::PENDING, AcceptanceStatus::CANCELLED])
            ->whereExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('acceptance_items')
                    ->whereColumn('acceptance_items.acceptance_id', 'acceptances.id')
                    ->whereNull('acceptance_items.deleted_at')
                    ->where('acceptance_items.sampleless', false);
            })
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('acceptance_items')
                    ->join('acceptance_item_samples', function ($join) {
                        $join->on('acceptance_items.id', '=', 'acceptance_item_samples.acceptance_item_id')
                            ->where('acceptance_item_samples.active', true); // Adjust status condition as needed
                    })
                    ->whereNull('acceptance_items.deleted_at')
                    ->whereColumn('acceptance_items.acceptance_id', 'acceptances.id');
            })
            ->whereExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('payments')
                    ->leftJoin("invoices", "payments.invoice_id", "=", "invoices.id")
                    ->whereColumn('invoices.id', 'acceptances.invoice_id')
                    ->havingRaw('COALESCE(SUM(payments.price), 0) >= (
                    SELECT COALESCE(SUM('.MoneySql::net('ai').'), 0)
                    FROM acceptance_items ai
                    WHERE ai.acceptance_id = acceptances.id
                    AND ai.deleted_at IS NULL
                )');
            })
            ->count();
    }

    /**
     * List acceptances waiting for financial check.
     * Returns acceptances with status WAITING_FOR_FINANCIAL_APPROVAL, i.e. every
     * reportable item is reported and approved but finance has not signed off.
     */
    public function listWaitingForFinancialCheck(array $queryData): LengthAwarePaginator
    {
        $query = Acceptance::query()
            ->where('status', AcceptanceStatus::WAITING_FOR_FINANCIAL_APPROVAL)
            ->where('financial_approved', false)
            ->with([
                'patient',
                'referrer',
                // The sums let the page show whether the invoice is fully paid,
                // which financial approval requires.
                'invoice' => function ($q) {
                    $q->withSum('invoiceItems', 'price')
                        ->withSum('invoiceItems', 'discount')
                        ->withSum('payments', 'price');
                },
                'financialApprovedBy',
                'acceptanceItems' => function ($q) {
                    $q->where('reportless', false)
                        ->with([
                            'test',
                            'method'
                        ]);
                }
            ]);

        if (isset($queryData['filters'])) {
            $this->applyFilters($query, $queryData['filters']);
        }

        if (isset($queryData['sort'])) {
            $query->orderBy(
                $queryData['sort'][self::SORT_FIELD] ?? 'acceptances.id',
                $queryData['sort'][self::SORT_DIRECTION] ?? 'desc'
            );
        } else {
            $query->orderBy('acceptances.id', 'desc');
        }

        return $query->paginate($queryData['pageSize'] ?? 10);
    }

    /**
     * List acceptances waiting for publishing.
     * Returns acceptances with status WAITING_FOR_PUBLISHING and financially approved.
     */
    public function listWaitingForPublish(array $queryData): LengthAwarePaginator
    {
        $query = Acceptance::query()
            ->where('status', AcceptanceStatus::WAITING_FOR_PUBLISHING)
            ->where('financial_approved', true)
            ->with([
                'patient:id,fullName,idNo,phone',
                'referrer:id,fullName,email,reportReceivers',
                'acceptanceItems' => function ($q) {
                    $q->where('reportless', false)
                        ->with([
                            'report',
                            'report.approver',
                            'report.publisher',
                            'test',
                            'method',
                            'patients'
                        ]);
                }
            ]);

        if (isset($queryData['filters'])) {
            $this->applyFilters($query, $queryData['filters']);
        }

        if (isset($queryData['sort'])) {
            $query->orderBy(
                $queryData['sort'][self::SORT_FIELD] ?? 'acceptances.id',
                $queryData['sort'][self::SORT_DIRECTION] ?? 'desc'
            );
        } else {
            $query->orderBy('acceptances.id', 'desc');
        }

        return $query->paginate($queryData['pageSize'] ?? 10);
    }
}

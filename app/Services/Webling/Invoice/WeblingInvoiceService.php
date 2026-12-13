<?php

declare(strict_types=1);

namespace App\Services\Webling\Invoice;

use App\Enums\DonorPaymentVerification;
use App\Exceptions\Webling\WeblingApiException;
use App\Services\Webling\Invoice\Dto\InvoiceCreateData;
use App\Services\Webling\WeblingApiService;
use App\Settings\WeblingApiSettings;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Service for working with invoices ("debitor") via Webling API.
 *
 * This service encapsulates invoice-related operations and uses
 * the WeblingApiService for HTTP communication.
 */
class WeblingInvoiceService
{
    public const string DonorInvoiceMarkerPrefix = 'HFM-DONOR-INVOICE:';

    public function __construct(public WeblingApiService $api, public WeblingApiSettings $settings) {}

    /**
     * List invoice (debitor) IDs with optional filter.
     *
     * Examples:
     * - index() → GET debitor (all IDs)
     * - index('`state`="paid"') → GET debitor?filter=...
     * - index([['state', '!=', 'paid']]) → GET debitor?filter=`state`!="paid"
     * - index([
     *     ['state', '!=', 'paid'],
     *     ['duedate', '<', 'TODAY()'],
     *   ]) → GET debitor?filter=`state`!="paid"AND`duedate`<TODAY()
     * - index(['state' => 'paid']) → GET debitor?filter=`state`="paid"
     *
     * @param  null|string|array<int,array{0:string,1:string,2:mixed}>|array<string,mixed>  $filter
     */
    // TODO(dead-code): Remove ignore when donor_event_invoices status sync is reintroduced.
    // @phpstan-ignore-next-line shipmonk.deadMethod
    public function index(null|string|array $filter = null): Response
    {
        if ($filter === null) {
            return $this->api->get('debitor');
        }

        $filterString = is_string($filter)
            ? $filter
            : $this->buildFilter($filter);

        $encoded = rawurlencode($filterString);

        return $this->api->get('debitor?filter='.$encoded);
    }

    /**
     * Convenience helper to create an invoice from discrete arguments.
     *
     * @param  array<int,array{amount_cents:int, title:string}>  $invoiceLines
     */
    public function createInvoiceFromParams(
        string $title,
        Carbon $date,
        Carbon $dueDate,
        array $addressLines,
        array $invoiceLines,
        int $accountingPeriodId,
        int $debitAccountId,
        int $creditAccountId,
    ): Response {
        $dto = new InvoiceCreateData(
            title: $title,
            date: $date,
            dueDate: $dueDate,
            addressLines: $addressLines,
            invoiceLines: $invoiceLines,
            accountingPeriodId: $accountingPeriodId,
            debitAccountId: $debitAccountId,
            creditAccountId: $creditAccountId,
        );

        return $this->createInvoice($dto);
    }

    /**
     * Create an invoice (debitor) in Webling.
     *
     * Accepts a DTO or a plain array. If array is provided, it will be
     * converted into a DTO first.
     *
     * Expected fields when passing an array:
     * - title: string
     * - date: Carbon|string (Y-m-d)
     * - duedate: Carbon|string (Y-m-d)
     * - address_lines: string[]
     * - invoice_lines: array<int, array{amount_cents: int, title: string}>
     * - accounting_period_id: int (defaults to settings; legacy period_id accepted as alias)
     * - debit_account_id: int (defaults to settings)
     * - credit_account_id: int (defaults to settings)
     * - period_group_id: int (derived from accounting_period_id via GET period/{id} when omitted)
     *
     * @param  InvoiceCreateData|array<string,mixed>  $data
     */
    public function createInvoice(InvoiceCreateData|array $data): Response
    {
        if (is_array($data)) {
            $data['accounting_period_id'] ??= $data['period_id'] ?? $data['periodId'] ?? $this->settings->accounting_period_id;
            $data['debit_account_id'] ??= $this->settings->debit_account_id;
            $data['credit_account_id'] ??= $this->settings->credit_account_id;
            $dto = InvoiceCreateData::fromArray($data);
        } else {
            $dto = $data;
            if (($dto->accountingPeriodId ?? 0) === 0) {
                $dto->accountingPeriodId = $this->settings->accounting_period_id;
            }

            if (($dto->debitAccountId ?? 0) === 0) {
                $dto->debitAccountId = $this->settings->debit_account_id;
            }

            if (($dto->creditAccountId ?? 0) === 0) {
                $dto->creditAccountId = $this->settings->credit_account_id;
            }
        }

        throw_if($dto->accountingPeriodId < 1, RuntimeException::class, 'Invalid Webling accounting period ID.');
        if ($dto->periodGroupId === 0) {
            $dto->periodGroupId = $this->periodGroupId($dto->accountingPeriodId);
        }

        return $this->api->post('debitor', $dto->toWeblingPayload());
    }

    /**
     * Create an invoice with the stable local invoice marker.
     *
     * @param  InvoiceCreateData|array<string,mixed>  $data
     */
    public function createInvoiceWithMarker(int $localInvoiceId, InvoiceCreateData|array $data): Response
    {
        $marker = $this->commentMarker($localInvoiceId);

        if (is_array($data)) {
            $data['comment'] = $marker;
        } else {
            $data->comment = $marker;
        }

        return $this->createInvoice($data);
    }

    public function commentMarker(int $localInvoiceId): string
    {
        return self::DonorInvoiceMarkerPrefix.$localInvoiceId;
    }

    /**
     * Derive the Webling web UI URL for a Debitor (verified against demo1.webling.ch).
     */
    public function debitorUrl(int $debitorId): string
    {
        return sprintf(
            '%s/admin#/accounting/%d/debitor/:debitor/view/%d',
            rtrim($this->settings->api_url, '/'),
            $this->settings->accounting_period_id,
            $debitorId,
        );
    }

    /**
     * Find full Debitor records whose comment exactly matches the marker.
     *
     * @return list<int>
     */
    public function findInvoiceIdsByCommentMarker(string $marker): array
    {
        $filter = rawurlencode('`comment`='.$this->formatValue($marker));
        $response = $this->api->get('debitor?format=full&filter='.$filter);
        $payload = $response->json();
        $objects = match (true) {
            ! is_array($payload) => [],
            isset($payload['objects']) && is_array($payload['objects']) => $payload['objects'],
            array_is_list($payload) => $payload,
            isset($payload['id']) => [$payload],
            default => [],
        };

        $ids = [];
        foreach ($objects as $key => $object) {
            if (is_int($object) || (is_string($object) && ctype_digit($object))) {
                $ids[] = (int) $object;

                continue;
            }

            if (! is_array($object)) {
                continue;
            }

            $comment = $object['properties']['comment'] ?? null;
            if ($comment !== $marker) {
                continue;
            }

            $id = $object['id'] ?? (is_int($key) ? null : $key);
            if (is_int($id) || (is_string($id) && ctype_digit($id))) {
                $ids[] = (int) $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Retrieve an invoice by ID.
     *
     * @throws WeblingApiException
     * @throws ConnectionException
     */
    public function getInvoice(int $id): Response
    {
        return $this->api->get('debitor/'.$id);
    }

    /**
     * Read and normalize the current live details of a Debitor from Webling.
     *
     * @return array{state:string,due_date:?string,invoice_number:?string,total_cents:int,remaining_cents:int}
     *
     * @throws WeblingApiException
     * @throws ConnectionException
     * @throws RuntimeException
     */
    public function invoiceDetails(int $debitorId): array
    {
        $payload = $this->getInvoice($debitorId)->json();

        return $this->normalizeInvoiceDetails($payload, $debitorId);
    }

    /**
     * Scope persisted cache keys by Webling host so demo and production mappings never collide.
     */
    protected function hostCacheScope(): string
    {
        return hash('sha256', rtrim($this->settings->api_url, '/'));
    }

    /**
     * Resolve the Webling periodgroup (Mandant) owning an accounting period.
     * Cached forever per host/period to keep batch refreshes well under Webling's 500 req/min limit.
     */
    public function periodGroupId(int $periodId): int
    {
        throw_if($periodId < 1, RuntimeException::class, 'Invalid Webling accounting period ID.');
        $key = 'webling:period-group:'.$this->hostCacheScope().':'.$periodId;

        return (int) Cache::rememberForever($key, function () use ($periodId): int {
            $periods = $this->readEvidenceObjects('period', [$periodId]);
            $parents = $this->objectIds($periods[$periodId]['parents'] ?? null);
            throw_unless($parents !== null && count($parents) === 1, RuntimeException::class, 'Webling period '.$periodId.' has no valid periodgroup parent.');

            return $parents[0];
        });
    }

    /**
     * Map account IDs to their accounttemplate IDs for cross-period settlement matching.
     * Accounts without a single valid accounttemplate link are omitted so settlement falls back to unclear.
     * Cached forever per host/account to keep batch refreshes well under Webling's 500 req/min limit.
     *
     * @param  list<int>  $accountIds
     * @return array<int, int>
     */
    public function accountTemplateIds(array $accountIds): array
    {
        $ids = array_values(array_unique(array_filter($accountIds, fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        $prefix = 'webling:account-template:'.$this->hostCacheScope().':';
        $result = [];
        $missing = [];
        foreach ($ids as $id) {
            $cached = Cache::get($prefix.$id);
            if (is_int($cached) && $cached > 0) {
                $result[$id] = $cached;
            } else {
                $missing[] = $id;
            }
        }

        if ($missing !== []) {
            $accounts = $this->readEvidenceObjects('account', $missing);
            foreach ($missing as $id) {
                $templates = $this->objectIds($accounts[$id]['links']['accounttemplate'] ?? null);
                if ($templates === null || count($templates) !== 1) {
                    continue;
                }

                Cache::forever($prefix.$id, $templates[0]);
                $result[$id] = $templates[0];
            }
        }

        return $result;
    }

    /**
     * Read supported bank receipts, including explicitly allowed single-booking excess income.
     * Period and account IDs come from the invoice's frozen verification context.
     * Multiple payments require distinct booking groups containing only their invoice receipt,
     * matching debtor accounts, and an exact paid-amount sum. Mixed multi-payment bookings,
     * refunds and reversals remain unclear. The latest booking date is the settlement date.
     * Cross-period settlements match booking periods by periodgroup and accounts by accounttemplate.
     *
     * @param  list<int>  $excessIncomeAccountIds
     * @return array{state:string,due_date:?string,invoice_number:?string,total_cents:int,remaining_cents:int,payment_verification:string,received_cents:?int,payment_date:?string,excess_cents:?int,writeoff_cents:?int}
     */
    public function settlementDetails(int $debitorId, int $bankAccountId, array $excessIncomeAccountIds, int $accountingPeriodId): array
    {
        $payload = $this->getInvoice($debitorId)->json();
        $details = $this->normalizeInvoiceDetails($payload, $debitorId);
        $writeoffCents = $this->amountInCents($payload['properties']['writeoffamount'] ?? null);
        $result = $details + [
            'payment_verification' => DonorPaymentVerification::Unverified->value,
            'received_cents' => null, 'payment_date' => null, 'excess_cents' => null,
            'writeoff_cents' => $writeoffCents !== null && $writeoffCents >= 0 ? $writeoffCents : null,
        ];
        $invoiceParents = $this->objectIds($payload['parents'] ?? null);
        $expectedParent = ($invoiceParents === [$accountingPeriodId]) ? $accountingPeriodId : $this->periodGroupId($accountingPeriodId);
        throw_unless($invoiceParents === [$expectedParent],
            RuntimeException::class, 'Invoice verification period is unavailable or does not match Webling.');

        if ($details['state'] !== 'paid') {
            return $result;
        }

        $result['payment_verification'] = DonorPaymentVerification::Unclear->value;
        $paidCents = $this->amountInCents($payload['properties']['paidamount'] ?? null);
        $payments = $payload['links']['payment'] ?? null;
        throw_unless($bankAccountId > 0, RuntimeException::class, 'Invoice verification bank account is unavailable.');

        if ($details['remaining_cents'] !== 0 || $paidCents === null || $paidCents <= 0
            || $writeoffCents === null || $writeoffCents < 0 || $details['total_cents'] !== $paidCents + $writeoffCents
            || ! is_array($payments) || ! array_is_list($payments) || $payments === []) {
            return $result;
        }

        $paymentEvidence = $this->paymentEvidence($payments, $debitorId, $paidCents);
        if ($paymentEvidence === null) {
            return $result;
        }

        $invoiceDebitorId = $this->invoiceEntryDebitorId($payload, $debitorId, $details['total_cents'], $writeoffCents);
        if ($invoiceDebitorId === null) {
            return $result;
        }

        $invoiceUnderPeriodGroup = $invoiceParents !== [$accountingPeriodId];
        $paymentUsesExpectedAccounts = array_values(array_unique($paymentEvidence['payment_bank_ids'])) === [$bankAccountId]
            && array_values(array_unique($paymentEvidence['payment_debitor_ids'])) === [$invoiceDebitorId];
        if (! $invoiceUnderPeriodGroup && ! $paymentUsesExpectedAccounts) {
            return $result;
        }

        $inlineTemplates = [];
        if (! $paymentUsesExpectedAccounts) {
            $inlineTemplates = $this->paymentAccountTemplates($paymentEvidence['payment_bank_ids'], $paymentEvidence['payment_debitor_ids'], $bankAccountId, $invoiceDebitorId);
            if ($inlineTemplates === null) {
                return $result;
            }
        }

        $booking = $this->paymentBookingEvidence($paymentEvidence['payment_groups'], count($payments), $accountingPeriodId, $invoiceParents[0], $invoiceUnderPeriodGroup);
        if ($booking === null) {
            return $result;
        }

        $entries = $this->readEvidenceObjects('entry', $booking['entry_ids']);
        $receivedCents = $this->verifiedReceivedCents($entries, $paymentEvidence, $inlineTemplates, $debitorId, $bankAccountId, $invoiceDebitorId, $excessIncomeAccountIds, $invoiceUnderPeriodGroup);
        if ($receivedCents === null) {
            return $result;
        }

        return array_replace($result, ['payment_verification' => DonorPaymentVerification::Verified->value, 'received_cents' => $receivedCents, 'payment_date' => $booking['date'], 'excess_cents' => $receivedCents - $paidCents]);
    }

    /**
     * Parse linked payment entries into per-payment indexes for settlement matching.
     *
     * @param  array<array-key, mixed>  $payments
     * @return array{payment_amounts:array<int,int>,payment_groups:array<int,int>,payment_bank_ids:array<int,int>,payment_debitor_ids:array<int,int>}|null
     */
    protected function paymentEvidence(array $payments, int $debitorId, int $paidCents): ?array
    {
        $paymentAmounts = [];
        $paymentGroups = [];
        $paymentBankIds = [];
        $paymentDebitorIds = [];
        foreach ($payments as $payment) {
            if (! is_array($payment)) {
                return null;
            }

            $paymentId = $this->objectId($payment['id'] ?? null);
            $parents = $this->objectIds($payment['parents'] ?? null);
            $debitAccounts = $this->objectIds($payment['links']['debit'] ?? null);
            $creditAccounts = $this->objectIds($payment['links']['credit'] ?? null);
            $paymentAmount = $this->amountInCents($payment['properties']['amount'] ?? null);
            if (($payment['type'] ?? null) !== 'entry'
                || $paymentId === null || $parents === null || count($parents) !== 1
                || $debitAccounts === null || count($debitAccounts) !== 1
                || $creditAccounts === null || count($creditAccounts) !== 1 || $creditAccounts[0] === $debitAccounts[0]
                || $this->objectIds($payment['links']['debitor'] ?? null) !== [$debitorId]
                || $paymentAmount === null || $paymentAmount <= 0 || isset($paymentAmounts[$paymentId])
                || in_array($parents[0], $paymentGroups, true)) {
                return null;
            }

            $paymentBankIds[$paymentId] = $debitAccounts[0];
            $paymentDebitorIds[$paymentId] = $creditAccounts[0];
            $paymentAmounts[$paymentId] = $paymentAmount;
            $paymentGroups[$paymentId] = $parents[0];
        }

        if (array_sum($paymentAmounts) !== $paidCents) {
            return null;
        }

        return [
            'payment_amounts' => $paymentAmounts,
            'payment_groups' => $paymentGroups,
            'payment_bank_ids' => $paymentBankIds,
            'payment_debitor_ids' => $paymentDebitorIds,
        ];
    }

    /**
     * Resolve the single Debitor account used by revenue and writeoff entries.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function invoiceEntryDebitorId(array $payload, int $debitorId, int $totalCents, int $writeoffCents): ?int
    {
        $invoiceDebitorIds = [];
        foreach (['revenue' => $totalCents, 'writeoff' => $writeoffCents] as $category => $expectedCents) {
            $invoiceEntries = $payload['links'][$category] ?? [];
            if (! is_array($invoiceEntries) || ! array_is_list($invoiceEntries)) {
                return null;
            }

            $sum = 0;
            $seenIds = [];
            foreach ($invoiceEntries as $invoiceEntry) {
                $id = is_array($invoiceEntry) ? $this->objectId($invoiceEntry['id'] ?? null) : null;
                $amount = $this->amountInCents($invoiceEntry['properties']['amount'] ?? null);
                $accountLink = $category === 'revenue' ? 'debit' : 'credit';
                $entryDebitorAccounts = $this->objectIds($invoiceEntry['links'][$accountLink] ?? null);
                if ($id === null || isset($seenIds[$id]) || $amount === null || $amount <= 0
                    || $entryDebitorAccounts === null || count($entryDebitorAccounts) !== 1
                    || $this->objectIds($invoiceEntry['links']['debitor'] ?? null) !== [$debitorId]) {
                    return null;
                }

                $invoiceDebitorIds[] = $entryDebitorAccounts[0];
                $seenIds[$id] = true;
                $sum += $amount;
            }

            if ($sum !== $expectedCents) {
                return null;
            }
        }

        $uniqueInvoiceDebitors = array_values(array_unique($invoiceDebitorIds));

        return count($uniqueInvoiceDebitors) === 1 ? $uniqueInvoiceDebitors[0] : null;
    }

    /**
     * Match payment bank/Debitor accounts to the frozen verification accounts by accounttemplate.
     *
     * @param  array<int, int>  $paymentBankIds
     * @param  array<int, int>  $paymentDebitorIds
     * @return array<int, int>|null
     */
    protected function paymentAccountTemplates(array $paymentBankIds, array $paymentDebitorIds, int $bankAccountId, int $invoiceDebitorId): ?array
    {
        $templates = $this->accountTemplateIds(array_merge([$bankAccountId, $invoiceDebitorId], array_values($paymentBankIds), array_values($paymentDebitorIds)));
        $bankTemplateId = $templates[$bankAccountId] ?? null;
        $debitorTemplateId = $templates[$invoiceDebitorId] ?? null;
        foreach (array_keys($paymentBankIds) as $paymentId) {
            if ($bankTemplateId === null || $debitorTemplateId === null
                || ($templates[$paymentBankIds[$paymentId]] ?? null) !== $bankTemplateId
                || ($templates[$paymentDebitorIds[$paymentId]] ?? null) !== $debitorTemplateId) {
                return null;
            }
        }

        return $templates;
    }

    /**
     * Validate payment booking groups and derive their entry IDs and latest booking date.
     *
     * @param  array<int, int>  $paymentGroups
     * @return array{entry_ids:list<int>,date:string}|null
     */
    protected function paymentBookingEvidence(array $paymentGroups, int $paymentsCount, int $accountingPeriodId, int $invoicePeriodGroupId, bool $invoiceUnderPeriodGroup): ?array
    {
        $groups = $this->readEvidenceObjects('entrygroup', array_values($paymentGroups));
        $allEntryIds = [];
        $date = '';
        foreach ($paymentGroups as $paymentId => $groupId) {
            $group = $groups[$groupId];
            $groupDate = $this->accountingDate($group['properties']['date'] ?? null);
            $entryIds = $this->objectIds($group['children']['entry'] ?? null);
            $groupParents = $this->objectIds($group['parents'] ?? null);
            if ($groupDate === null || $entryIds === null || count($entryIds) < 1 || count($entryIds) > ($paymentsCount === 1 ? 2 : 1)
                || ! in_array($paymentId, $entryIds, true)
                || $groupParents === null || count($groupParents) !== 1) {
                return null;
            }

            if ($groupParents[0] !== $accountingPeriodId
                && (! $invoiceUnderPeriodGroup
                    || $groupParents[0] === $invoicePeriodGroupId
                    || $this->periodGroupId($groupParents[0]) !== $invoicePeriodGroupId)) {
                return null;
            }

            if (array_intersect($allEntryIds, $entryIds) !== []) {
                return null;
            }

            $allEntryIds = array_merge($allEntryIds, $entryIds);
            $date = max($date, $groupDate);
        }

        return ['entry_ids' => $allEntryIds, 'date' => $date];
    }

    /**
     * Verify payment and excess entries and return the total received cents.
     *
     * @param  array<int, array<string, mixed>>  $entries
     * @param  array{payment_amounts:array<int,int>,payment_groups:array<int,int>,payment_bank_ids:array<int,int>,payment_debitor_ids:array<int,int>}  $paymentEvidence
     * @param  array<int, int>  $inlineTemplates
     * @param  list<int>  $excessIncomeAccountIds
     */
    protected function verifiedReceivedCents(array $entries, array $paymentEvidence, array $inlineTemplates, int $debitorId, int $bankAccountId, int $invoiceDebitorId, array $excessIncomeAccountIds, bool $invoiceUnderPeriodGroup): ?int
    {
        $entryAccountIds = [];
        if ($invoiceUnderPeriodGroup) {
            foreach ($entries as $entry) {
                $debits = $this->objectIds($entry['links']['debit'] ?? null);
                $credits = $this->objectIds($entry['links']['credit'] ?? null);
                if ($debits === null || count($debits) !== 1 || $credits === null || count($credits) !== 1) {
                    return null;
                }

                if ($debits[0] !== $bankAccountId) {
                    $entryAccountIds[] = $debits[0];
                }

                if ($credits[0] !== $invoiceDebitorId && ! in_array($credits[0], $excessIncomeAccountIds, true)) {
                    $entryAccountIds[] = $credits[0];
                }
            }
        }

        $templates = $inlineTemplates;
        if ($entryAccountIds !== []) {
            $templates = $this->accountTemplateIds(array_merge([$bankAccountId, $invoiceDebitorId], $excessIncomeAccountIds, array_keys($inlineTemplates), $entryAccountIds));
        }

        $matchesAccount = fn (int $actual, int $expected): bool => $actual === $expected
            || (isset($templates[$actual], $templates[$expected]) && $templates[$actual] === $templates[$expected]);
        $matchesAnyAccount = (fn (int $actual, array $expectedIds): bool => array_any($expectedIds, fn ($expected): bool => $matchesAccount($actual, $expected)));

        $receivedCents = 0;
        foreach ($entries as $entryId => $entry) {
            $paymentId = isset($paymentEvidence['payment_amounts'][$entryId]) ? $entryId : array_key_first($paymentEvidence['payment_amounts']);
            $groupId = $paymentEvidence['payment_groups'][$paymentId];
            $amountCents = $this->amountInCents($entry['properties']['amount'] ?? null);
            $debits = $this->objectIds($entry['links']['debit'] ?? null);
            $credits = $this->objectIds($entry['links']['credit'] ?? null);
            if ($amountCents === null || $amountCents <= 0 || $this->objectIds($entry['parents'] ?? null) !== [$groupId]
                || $debits === null || count($debits) !== 1 || ! $matchesAccount($debits[0], $bankAccountId)
                || $credits === null || count($credits) !== 1) {
                return null;
            }

            if ($entryId === $paymentId) {
                if (! $matchesAccount($credits[0], $invoiceDebitorId) || $amountCents !== $paymentEvidence['payment_amounts'][$paymentId]
                    || $this->objectIds($entry['links']['debitor'] ?? null) !== [$debitorId]) {
                    return null;
                }
            } elseif ($this->objectIds($entry['links']['debitor'] ?? []) !== []
                || $matchesAccount($credits[0], $bankAccountId) || $matchesAccount($credits[0], $invoiceDebitorId)
                || ! $matchesAnyAccount($credits[0], $excessIncomeAccountIds)) {
                return null;
            }

            $receivedCents += $amountCents;
        }

        return $receivedCents;
    }

    /**
     * @return array{state:string,due_date:?string,invoice_number:?string,total_cents:int,remaining_cents:int}
     */
    protected function normalizeInvoiceDetails(mixed $payload, int $debitorId): array
    {
        throw_unless(is_array($payload) && ($payload['type'] ?? null) === 'debitor', RuntimeException::class, 'Webling returned an invalid Debitor type for ID '.$debitorId.'.');
        $properties = $payload['properties'] ?? null;
        throw_unless(is_array($properties), RuntimeException::class, 'Webling returned an unreadable Debitor payload for ID '.$debitorId.'.');

        $state = $properties['state'] ?? null;
        throw_unless(is_string($state) && $state !== '', RuntimeException::class, 'Webling returned no Debitor state for ID '.$debitorId.'.');

        $dueDate = $properties['duedate'] ?? null;
        throw_if($dueDate !== null && $dueDate !== '' && $this->accountingDate($dueDate) === null, RuntimeException::class, 'Webling returned an invalid Debitor due date for ID '.$debitorId.'.');
        $totalCents = $this->amountInCents($properties['totalamount'] ?? null);
        $remainingCents = $this->amountInCents($properties['remainingamount'] ?? null);
        throw_if($totalCents === null || $remainingCents === null, RuntimeException::class, 'Webling returned invalid Debitor amounts for ID '.$debitorId.'.');

        return [
            'state' => $state,
            'due_date' => is_string($dueDate) && $dueDate !== '' ? $dueDate : null,
            'invoice_number' => is_numeric($properties['debitorid'] ?? null) ? (string) (int) $properties['debitorid'] : null,
            'total_cents' => $totalCents,
            'remaining_cents' => $remainingCents,
        ];
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array<string, mixed>>
     */
    protected function readEvidenceObjects(string $type, array $ids): array
    {
        $path = $type.'/'.implode(',', $ids);
        try {
            $payload = $this->api->get($path)->json();
        } catch (WeblingApiException $weblingApiException) {
            throw_if($weblingApiException->category === WeblingApiException::NotFound, RuntimeException::class, 'Webling payment evidence was not found at '.$path.'.', 0, $weblingApiException);

            throw $weblingApiException;
        }

        throw_unless(is_array($payload), RuntimeException::class, 'Webling returned unreadable payment evidence at '.$path.'.');
        $objects = isset($payload['type']) ? [$payload + ['id' => $ids[0]]] : ($payload['objects'] ?? $payload);
        throw_unless(is_array($objects) && array_is_list($objects), RuntimeException::class, 'Webling returned unreadable payment evidence at '.$path.'.');
        $indexed = [];
        foreach ($objects as $object) {
            $id = is_array($object) ? $this->objectId($object['id'] ?? null) : null;
            throw_if($id === null || ($object['type'] ?? null) !== $type || ! is_array($object['properties'] ?? null)
                || ! in_array($id, $ids, true) || isset($indexed[$id]), RuntimeException::class, 'Webling returned inconsistent payment evidence at '.$path.'.');
            $indexed[$id] = $object;
        }

        throw_if(count($indexed) !== count($ids), RuntimeException::class, 'Webling returned incomplete payment evidence at '.$path.'.');

        return $indexed;
    }

    protected function amountInCents(mixed $amount): ?int
    {
        if ((! is_int($amount) && ! is_float($amount) && ! is_string($amount))
            || ! preg_match('/\A(-?)([0-9]{1,15})(?:\.([0-9]{1,2}))?\z/', (string) $amount, $matches)) {
            return null;
        }

        $cents = (int) $matches[2] * 100 + (int) str_pad($matches[3] ?? '', 2, '0');

        return $matches[1] === '-' ? -$cents : $cents;
    }

    protected function objectId(mixed $id): ?int
    {
        if (! is_int($id) && ! is_string($id)) {
            return null;
        }

        $id = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $id === false ? null : $id;
    }

    /** @return list<int>|null */
    protected function objectIds(mixed $ids): ?array
    {
        if (! is_array($ids) || ! array_is_list($ids)) {
            return null;
        }

        $normalized = [];
        foreach ($ids as $id) {
            $id = $this->objectId($id);
            if ($id === null || in_array($id, $normalized, true)) {
                return null;
            }

            $normalized[] = $id;
        }

        return $normalized;
    }

    protected function accountingDate(mixed $date): ?string
    {
        if (! is_string($date) || ! preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $date, $matches)
            || ! checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])) {
            return null;
        }

        return $date;
    }

    /**
     * Update an invoice by ID.
     *
     * @param  array<string,mixed>  $data  Invoice payload updates
     */
    // Temporarily unused in active flows; kept for upcoming Webling sync operations.
    // TODO(dead-code): Remove ignore when invoice update flow is reintroduced.
    // @phpstan-ignore-next-line shipmonk.deadMethod
    public function updateInvoice(int $id, array $data): Response
    {
        return $this->api->put('debitor/'.$id, $data);
    }

    /**
     * Delete an invoice by ID.
     *
     * @throws WeblingApiException
     * @throws ConnectionException
     */
    public function deleteInvoice(int $id): Response
    {
        return $this->api->delete('debitor/'.$id);
    }

    /**
     * Build a Webling filter string from an array definition.
     *
     * Supported forms:
     * - ['field' => value, 'field2' => value2]
     * - [[field, operator, value], [field2, operator, value2]]
     * Values:
     * - strings are quoted: "value"
     * - numbers are kept as-is
     * - Carbon|string dates are quoted as YYYY-MM-DD
     * - UPPERCASE_FUNCTION() values are kept as-is (no quotes)
     *
     * @param  array<int,array{0:string,1:string,2:mixed}>|array<string,mixed>  $conditions
     */
    protected function buildFilter(array $conditions): string
    {
        $parts = [];

        // Associative array of equals
        if ($this->isAssoc($conditions)) {
            foreach ($conditions as $field => $value) {
                $parts[] = $this->quoteName((string) $field).'='.$this->formatValue($value);
            }
        } else {
            // List of triplets
            foreach ($conditions as $cond) {
                if (! is_array($cond) || count($cond) !== 3) {
                    continue; // ignore invalid entries silently
                }

                [$field, $op, $value] = $cond;
                $parts[] = $this->quoteName((string) $field).trim((string) $op).$this->formatValue($value);
            }
        }

        return implode('AND', $parts);
    }

    protected function isAssoc(array $arr): bool
    {
        if ($arr === []) {
            return false;
        }

        return array_keys($arr) !== range(0, count($arr) - 1);
    }

    /**
     * Quote a field name for Webling filter: `field`.
     */
    protected function quoteName(string $name): string
    {
        return '`'.str_replace('`', '', $name).'`';
    }

    /**
     * Format a value for the filter string.
     */
    protected function formatValue(mixed $value): string
    {
        if ($value instanceof Carbon) {
            return '"'.$value->format('Y-m-d').'"';
        }

        if (is_string($value)) {
            // If looks like an UPPERCASE_FUNCTION(), keep it as-is.
            if (preg_match('/^[A-Z_]+\(\)$/', $value) === 1) {
                return $value;
            }

            return '"'.str_replace('"', '\"', $value).'"';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_numeric($value)) {
            return (string) $value;
        }

        if ($value === null) {
            return 'NULL';
        }

        // Fallback to JSON string
        return '"'.addslashes((string) $value).'"';
    }
}

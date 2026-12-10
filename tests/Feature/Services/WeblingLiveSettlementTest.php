<?php

declare(strict_types=1);

use App\Exceptions\Webling\WeblingApiException;
use App\Services\Webling\Invoice\WeblingInvoiceService;
use App\Services\Webling\WeblingApiService;
use App\Settings\WeblingApiSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Opt-in live contract tests against Webling's public demo instance (v310+).
 * Created debitors are deleted in teardown; any created demo periods or accounts
 * are intentionally left in place because the public demo resets daily.
 *
 * Run:
 *   WEBLING_LIVE_URL=https://demo1.webling.ch WEBLING_LIVE_API_KEY=<32-char-key> vendor/bin/pest --group=live
 */
describe('live Webling demo contract', function (): void {
    /** @var list<int> */
    $createdDebitorIds = [];

    beforeEach(function () use (&$createdDebitorIds): void {
        $createdDebitorIds = [];
        $url = rtrim((string) getenv('WEBLING_LIVE_URL'), '/');
        $key = (string) getenv('WEBLING_LIVE_API_KEY');
        if ($url === '' || $key === '') {
            return;
        }

        throw_unless(
            (bool) preg_match('/\Ahttps:\/\/demo\d*\.webling\.ch\z/', $url),
            RuntimeException::class,
            'Refusing to run live Webling tests against non-demo host: '.$url,
        );

        Cache::flush();
        Http::preventStrayRequests(false);
        WeblingApiSettings::fake([
            'api_url' => $url,
            'api_key' => $key,
            'accounting_period_id' => 1,
            'debit_account_id' => 1,
            'credit_account_id' => 1,
            'bank_account_id' => null,
            'excess_income_account_id' => null,
        ]);
    });

    afterEach(function () use (&$createdDebitorIds): void {
        if ($createdDebitorIds === []) {
            return;
        }

        $invoiceService = app(WeblingInvoiceService::class);
        foreach ($createdDebitorIds as $debitorId) {
            try {
                $invoiceService->deleteInvoice($debitorId);
            } catch (Throwable) {
            }
        }
    });

    it('derives periodgroup for legacy period_id creation and verifies same-period and cross-period payments', function () use (&$createdDebitorIds): void {
        $api = app(WeblingApiService::class);
        $invoiceService = app(WeblingInvoiceService::class);

        $periodGroupPayload = $api->get('periodgroup?format=full')->json();
        $periodGroupList = is_array($periodGroupPayload['objects'] ?? null) ? $periodGroupPayload['objects'] : (array) $periodGroupPayload;
        $targetPeriodGroup = collect($periodGroupList)->first(
            fn (array $periodGroup): bool => ($periodGroup['children']['debitorcategory'] ?? []) !== [],
        ) ?? $periodGroupList[0];
        $periodGroupId = (int) $targetPeriodGroup['id'];
        $periodChainId = (int) ($targetPeriodGroup['children']['periodchain'][0] ?? 0);
        expect($periodGroupId)->toBeGreaterThan(0)->and($periodChainId)->toBeGreaterThan(0);

        $periodIds = array_map('intval', $targetPeriodGroup['children']['period'] ?? []);
        $periods = $api->get('period/'.implode(',', $periodIds))->json();
        $openPeriods = collect($periods)
            ->filter(fn (array $period): bool => ($period['properties']['state'] ?? null) === 'open')
            ->sortBy(fn (array $period): string => (string) ($period['properties']['from'] ?? ''))
            ->values();
        expect($openPeriods)->not->toBeEmpty();
        $currentPeriod = $openPeriods->first();
        $currentPeriodId = (int) $currentPeriod['id'];
        $currentPeriodDate = (string) $currentPeriod['properties']['from'];
        expect($invoiceService->periodGroupId($currentPeriodId))->toBe($periodGroupId);

        $accountGroupIds = array_map('intval', $currentPeriod['children']['accountgroup'] ?? []);
        $accountGroupsById = collect($api->get('accountgroup/'.implode(',', $accountGroupIds))->json())->keyBy('id');
        $accountIds = $accountGroupsById
            ->flatMap(fn (array $accountGroup): array => $accountGroup['children']['account'] ?? [])
            ->map(fn (mixed $accountId): int => (int) $accountId)
            ->values()
            ->all();
        $accounts = collect($api->get('account/'.implode(',', $accountIds))->json());

        $findAccountByTitleAndType = fn (string $title, string $groupType): array => $accounts->firstOrFail(
            fn (array $account): bool => ($account['properties']['title'] ?? null) === $title
                && ($accountGroupsById->get($account['parents'][0] ?? 0)['properties']['type'] ?? null) === $groupType,
        );
        $currentDebitAccount = $findAccountByTitleAndType('Debitoren', 'assets');
        $currentCreditAccount = $findAccountByTitleAndType('Einnahmen aus Veranstaltungen', 'income');
        $currentBankAccount = $findAccountByTitleAndType('Bank', 'assets');

        $nextYear = (int) substr((string) $currentPeriod['properties']['to'], 0, 4) + 1;
        $nextPeriod = collect($periods)->first(
            fn (array $period): bool => ($period['properties']['state'] ?? null) === 'open'
                && str_starts_with((string) ($period['properties']['from'] ?? ''), (string) $nextYear),
        );
        if ($nextPeriod === null) {
            $nextPeriodId = (int) $api->post('period', [
                'properties' => [
                    'title' => 'Rechnungsjahr '.$nextYear,
                    'from' => $nextYear.'-01-01',
                    'to' => $nextYear.'-12-31',
                    'state' => 'open',
                ],
                'parents' => [$periodGroupId],
                'links' => ['periodchain' => [$periodChainId]],
            ])->json();
            $nextPeriodDate = $nextYear.'-01-05';
        } else {
            $nextPeriodId = (int) $nextPeriod['id'];
            $nextPeriodDate = (string) $nextPeriod['properties']['from'];
        }

        $debitTemplateId = (int) $currentDebitAccount['links']['accounttemplate'][0];
        $bankTemplateId = (int) $currentBankAccount['links']['accounttemplate'][0];
        $nextDebitAccountId = (int) ($api->post('period/'.$nextPeriodId.'/account', ['accounttemplateId' => $debitTemplateId])->json()['id'] ?? 0);
        $nextBankAccountId = (int) ($api->post('period/'.$nextPeriodId.'/account', ['accounttemplateId' => $bankTemplateId])->json()['id'] ?? 0);
        $idempotentDebitAccountId = (int) ($api->post('period/'.$nextPeriodId.'/account', ['accounttemplateId' => $debitTemplateId])->json()['id'] ?? 0);
        expect($nextDebitAccountId)->toBeGreaterThan(0)
            ->and($nextBankAccountId)->toBeGreaterThan(0)
            ->and($idempotentDebitAccountId)->toBe($nextDebitAccountId);

        $settings = app(WeblingApiSettings::class);
        $settings->accounting_period_id = $currentPeriodId;
        $settings->debit_account_id = (int) $currentDebitAccount['id'];
        $settings->credit_account_id = (int) $currentCreditAccount['id'];
        $settings->bank_account_id = (int) $currentBankAccount['id'];

        $samePeriodMarker = 'HFM-LIVE-SAME:'.Str::uuid();
        $samePeriodCreate = $invoiceService->createInvoice([
            'title' => 'HFM Live Same-Period Test',
            'date' => $currentPeriodDate,
            'duedate' => $currentPeriodDate,
            'address_lines' => ['Test Donor', 'Street 1', '8400 Winterthur'],
            'period_id' => $currentPeriodId,
            'comment' => $samePeriodMarker,
            'invoice_lines' => [['amount_cents' => 1500, 'title' => 'Same-period probe']],
        ]);
        expect($samePeriodCreate->status())->toBe(201);
        $samePeriodDebitorId = (int) $samePeriodCreate->json();
        $createdDebitorIds[] = $samePeriodDebitorId;
        expect($invoiceService->getInvoice($samePeriodDebitorId)->json()['parents'])->toBe([$periodGroupId]);

        $samePeriodPay = $api->put('debitor/'.$samePeriodDebitorId, [
            'links' => [
                'payment' => [[
                    'type' => 'entry',
                    'properties' => ['amount' => 15, 'title' => 'same-period payment'],
                    'parents' => [[
                        'type' => 'entrygroup',
                        'properties' => ['date' => $currentPeriodDate, 'title' => 'Zahlung'],
                        'parents' => [$currentPeriodId],
                    ]],
                    'links' => ['credit' => [(int) $currentDebitAccount['id']], 'debit' => [(int) $currentBankAccount['id']]],
                ]],
            ],
        ]);
        expect($samePeriodPay->successful())->toBeTrue();

        $samePeriodSettlement = $invoiceService->settlementDetails($samePeriodDebitorId, (int) $currentBankAccount['id'], [], $currentPeriodId);
        expect($samePeriodSettlement['payment_verification'])->toBe('verified')
            ->and($samePeriodSettlement['received_cents'])->toBe(1500)
            ->and($samePeriodSettlement['payment_date'])->toBe($currentPeriodDate);

        $crossPeriodMarker = 'HFM-LIVE-CROSS:'.Str::uuid();
        $crossPeriodCreate = $invoiceService->createInvoice([
            'title' => 'HFM Live Cross-Period Test',
            'date' => $currentPeriodDate,
            'duedate' => $currentPeriodDate,
            'address_lines' => ['Test Donor', 'Street 1', '8400 Winterthur'],
            'comment' => $crossPeriodMarker,
            'invoice_lines' => [['amount_cents' => 2500, 'title' => 'Cross-period probe']],
        ]);
        expect($crossPeriodCreate->status())->toBe(201);
        $crossPeriodDebitorId = (int) $crossPeriodCreate->json();
        $createdDebitorIds[] = $crossPeriodDebitorId;
        expect($invoiceService->findInvoiceIdsByCommentMarker($crossPeriodMarker))->toBe([$crossPeriodDebitorId]);

        expect(fn () => $api->put('debitor/'.$crossPeriodDebitorId, [
            'links' => [
                'payment' => [[
                    'type' => 'entry',
                    'properties' => ['amount' => 25, 'title' => 'wrong period accounts'],
                    'parents' => [[
                        'type' => 'entrygroup',
                        'properties' => ['date' => $nextPeriodDate, 'title' => 'Zahlung'],
                        'parents' => [$nextPeriodId],
                    ]],
                    'links' => ['credit' => [(int) $currentDebitAccount['id']], 'debit' => [(int) $currentBankAccount['id']]],
                ]],
            ],
        ]))->toThrow(WeblingApiException::class);

        $crossPeriodPay = $api->put('debitor/'.$crossPeriodDebitorId, [
            'links' => [
                'payment' => [[
                    'type' => 'entry',
                    'properties' => ['amount' => 25, 'title' => 'cross-period payment'],
                    'parents' => [[
                        'type' => 'entrygroup',
                        'properties' => ['date' => $nextPeriodDate, 'title' => 'Zahlung'],
                        'parents' => [$nextPeriodId],
                    ]],
                    'links' => ['credit' => [$nextDebitAccountId], 'debit' => [$nextBankAccountId]],
                ]],
            ],
        ]);
        expect($crossPeriodPay->successful())->toBeTrue();

        $crossPeriodSettlement = $invoiceService->settlementDetails($crossPeriodDebitorId, (int) $currentBankAccount['id'], [], $currentPeriodId);
        expect($crossPeriodSettlement['state'])->toBe('paid')
            ->and($crossPeriodSettlement['payment_verification'])->toBe('verified')
            ->and($crossPeriodSettlement['received_cents'])->toBe(2500)
            ->and($crossPeriodSettlement['payment_date'])->toBe($nextPeriodDate)
            ->and($crossPeriodSettlement['excess_cents'])->toBe(0);
    })->skip(
        fn (): bool => (string) getenv('WEBLING_LIVE_URL') === '' || (string) getenv('WEBLING_LIVE_API_KEY') === '',
        'Set WEBLING_LIVE_URL and WEBLING_LIVE_API_KEY to run live Webling demo tests.',
    )->group('live');
});

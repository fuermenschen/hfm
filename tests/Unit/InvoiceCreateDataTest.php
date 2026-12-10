<?php

use App\Services\Webling\Invoice\Dto\InvoiceCreateData;
use Carbon\Carbon;

it('applies default title and due date when missing', function () {
    $today = Carbon::parse('2025-09-10');
    Carbon::setTestNow($today);

    $dto = InvoiceCreateData::fromArray([
        // title omitted to trigger default
        'date' => $today,
        'address_lines' => ['Max Mustermann', 'Musterweg 1', '8000 Zürich'],
        'period_id' => 0,
        'invoice_lines' => [
            ['amount_cents' => 1000, 'title' => 'Test'],
        ],
        'accounting_period_id' => 0,
        'debit_account_id' => 0,
        'credit_account_id' => 0,
    ]);

    expect($dto->title)->toBe('Rechnung')
        ->and($dto->dueDate->toDateString())->toBe('2025-10-10');

    $payload = $dto->toWeblingPayload();
    expect($payload['properties']['title'])->toBe('Rechnung')
        ->and($payload['properties']['date'])->toBe('2025-09-10')
        ->and($payload['properties']['duedate'])->toBe('2025-10-10');
});

it('converts integer cents to Webling currency amounts and writes comments', function (): void {
    $dto = new InvoiceCreateData(
        title: 'Invoice',
        date: Carbon::parse('2025-09-10'),
        dueDate: Carbon::parse('2025-09-24'),
        addressLines: ['Donor'],
        invoiceLines: [['amount_cents' => 999, 'title' => 'Test']],
        accountingPeriodId: 20,
        debitAccountId: 30,
        creditAccountId: 40,
        comment: 'HFM-DONOR-INVOICE:99',
        periodGroupId: 800,
    );

    $payload = $dto->toWeblingPayload();

    expect($payload['properties']['comment'])->toBe('HFM-DONOR-INVOICE:99')
        ->and($payload['parents'])->toBe([800])
        ->and($payload['links']['revenue'][0]['properties']['amount'])->toBe(9.99)
        ->and($payload['links']['revenue'][0]['parents'][0]['parents'])->toBe([20]);
});

it('uses periodGroupId for debitor parents while keeping accountingPeriodId on revenue entrygroups', function (): void {
    $dto = InvoiceCreateData::fromArray([
        'title' => 'Invoice',
        'date' => '2026-06-01',
        'duedate' => '2026-07-01',
        'address_lines' => ['Donor'],
        'period_id' => 11224,
        'period_group_id' => 800,
        'accounting_period_id' => 11224,
        'debit_account_id' => 30,
        'credit_account_id' => 40,
        'invoice_lines' => [['amount_cents' => 1000, 'title' => 'Line']],
    ]);

    $payload = $dto->toWeblingPayload();

    expect($payload['parents'])->toBe([800])
        ->and($payload['links']['revenue'][0]['parents'][0]['parents'])->toBe([11224]);
});

it('does not leak legacy period_id into periodGroupId when period_group_id is omitted', function (): void {
    $dto = InvoiceCreateData::fromArray([
        'title' => 'Legacy input',
        'date' => '2026-06-01',
        'duedate' => '2026-07-01',
        'address_lines' => ['Donor'],
        'period_id' => 11224,
        'debit_account_id' => 30,
        'credit_account_id' => 40,
        'invoice_lines' => [['amount_cents' => 1000, 'title' => 'Line']],
    ]);

    expect($dto->periodGroupId)->toBe(0)
        ->and($dto->accountingPeriodId)->toBe(11224);
});

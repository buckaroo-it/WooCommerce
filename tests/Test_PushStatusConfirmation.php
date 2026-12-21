<?php

declare(strict_types=1);

use Buckaroo\Woocommerce\PaymentProcessors\PushStatusConfirmation;
use Buckaroo\Woocommerce\ResponseParser\FormDataParser;
use Buckaroo\Woocommerce\ResponseParser\JsonParser;
use Buckaroo\Woocommerce\Services\BuckarooClient;
use BuckarooDeps\Buckaroo\Transaction\Response\TransactionResponse;
use PHPUnit\Framework\TestCase;

/**
 * A push that reports a payment is processed only when Buckaroo reports the same
 * transaction as paid, for the same invoice, amount and currency.
 */
class Test_PushStatusConfirmation extends TestCase
{
    private const KEY = 'E213D80EA4D342EF9F8D9D11023614A0';

    private const INVITATION_KEY = 'A1B2C3D4E5F60718293A4B5C6D7E8F90';

    public function test_a_payment_buckaroo_reports_as_paid_is_confirmed(): void
    {
        $client = $this->createMock(BuckarooClient::class);
        $client->expects($this->once())
            ->method('transactionStatus')
            ->with(self::KEY)
            ->willReturn($this->status());

        $this->assertTrue(PushStatusConfirmation::confirms($client, $this->push()));
    }

    /** @dataProvider differences */
    public function test_a_payment_buckaroo_does_not_report_the_same_way_is_refused(array $push, array $status): void
    {
        $client = $this->createMock(BuckarooClient::class);
        $client->method('transactionStatus')->willReturn($this->status($status));

        $this->assertFalse(PushStatusConfirmation::confirms($client, $this->push($push)));
    }

    public function differences(): array
    {
        return [
            'not paid at Buckaroo' => [[], ['Status' => ['Code' => ['Code' => 890]]]],
            'other invoice' => [[], ['Invoice' => '1002']],
            'other amount' => [['brq_amount' => '100.00'], []],
            'other currency' => [['brq_currency' => 'USD'], []],
        ];
    }

    public function test_a_failed_lookup_is_refused(): void
    {
        $client = $this->createMock(BuckarooClient::class);
        $client->method('transactionStatus')->willThrowException(new RuntimeException('timeout'));

        $this->assertFalse(PushStatusConfirmation::confirms($client, $this->push()));
    }

    public function test_the_check_tells_a_failed_lookup_from_a_different_answer(): void
    {
        $failing = $this->createMock(BuckarooClient::class);
        $failing->method('transactionStatus')->willThrowException(new RuntimeException('timeout'));
        $this->assertSame(PushStatusConfirmation::LOOKUP_FAILED, PushStatusConfirmation::check($failing, $this->push()));

        $other = $this->createMock(BuckarooClient::class);
        $other->method('transactionStatus')->willReturn($this->status(['Status' => ['Code' => ['Code' => 890]]]));
        $this->assertSame(PushStatusConfirmation::NOT_CONFIRMED, PushStatusConfirmation::check($other, $this->push()));

        $same = $this->createMock(BuckarooClient::class);
        $same->method('transactionStatus')->willReturn($this->status());
        $this->assertSame(PushStatusConfirmation::CONFIRMED, PushStatusConfirmation::check($same, $this->push()));
    }

    public function test_an_incomplete_lookup_answer_is_refused(): void
    {
        $client = $this->createMock(BuckarooClient::class);
        $client->method('transactionStatus')->willReturn(new TransactionResponse(null, ['Status' => ['Code' => ['Code' => 190]]]));

        $this->assertFalse(PushStatusConfirmation::confirms($client, $this->push()));
    }

    public function test_a_payment_without_transaction_key_is_refused(): void
    {
        $client = $this->createMock(BuckarooClient::class);
        $client->expects($this->never())->method('transactionStatus');

        $this->assertFalse(PushStatusConfirmation::confirms($client, $this->push(['brq_transactions' => ''])));
    }

    public function test_a_push_that_names_several_transactions_is_confirmed_by_the_payment(): void
    {
        $client = $this->createMock(BuckarooClient::class);
        $client->expects($this->once())
            ->method('transactionStatus')
            ->with(self::KEY)
            ->willReturn($this->status());

        $push = $this->push(['brq_transactions' => self::INVITATION_KEY . ',' . self::KEY]);

        $this->assertSame(PushStatusConfirmation::CONFIRMED, PushStatusConfirmation::check($client, $push));
    }

    public function test_a_push_that_names_several_transactions_is_refused_when_none_is_paid(): void
    {
        $client = $this->createMock(BuckarooClient::class);
        $client->expects($this->exactly(2))
            ->method('transactionStatus')
            ->willReturn($this->status(['Status' => ['Code' => ['Code' => 890]]]));

        $push = $this->push(['brq_transactions' => self::INVITATION_KEY . ',' . self::KEY]);

        $this->assertSame(PushStatusConfirmation::NOT_CONFIRMED, PushStatusConfirmation::check($client, $push));
    }

    public function test_a_status_code_that_is_not_a_number_is_refused(): void
    {
        $client = $this->createMock(BuckarooClient::class);
        $client->expects($this->never())->method('transactionStatus');

        $this->assertFalse(PushStatusConfirmation::confirms($client, $this->push(['brq_statuscode' => '190x'])));
    }

    public function test_other_pushes_are_not_looked_up(): void
    {
        $client = $this->createMock(BuckarooClient::class);
        $client->expects($this->never())->method('transactionStatus');

        $this->assertTrue(PushStatusConfirmation::confirms($client, $this->push(['brq_statuscode' => '890'])));
        $this->assertTrue(PushStatusConfirmation::confirms($client, $this->push(['brq_amount' => '0.00'])));
        $this->assertTrue(PushStatusConfirmation::confirms($client, $this->push(['brq_amount_credit' => '40.05'])));
        $this->assertTrue(PushStatusConfirmation::confirms($client, $this->push(['brq_datarequest' => 'DATA-REQUEST-KEY'])));
        $this->assertTrue(PushStatusConfirmation::confirms($client, $this->push(['brq_relatedtransaction_refund' => self::KEY])));
        $this->assertTrue(PushStatusConfirmation::confirms($client, new JsonParser(['Transaction' => ['Key' => self::KEY]])));
    }

    private function push(array $override = []): FormDataParser
    {
        return new FormDataParser(array_merge([
            'brq_amount' => '40.05',
            'brq_currency' => 'EUR',
            'brq_invoicenumber' => '1001',
            'brq_statuscode' => '190',
            'brq_transactions' => self::KEY,
        ], $override));
    }

    private function status(array $override = []): TransactionResponse
    {
        return new TransactionResponse(null, array_merge([
            'Key' => self::KEY,
            'Status' => ['Code' => ['Code' => 190]],
            'Invoice' => '1001',
            'Currency' => 'EUR',
            'AmountDebit' => 40.05,
        ], $override));
    }
}

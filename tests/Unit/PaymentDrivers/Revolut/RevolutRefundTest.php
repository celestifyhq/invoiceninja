<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace Tests\Unit\PaymentDrivers\Revolut;

use App\Exceptions\PaymentRefundFailed;
use App\Models\CompanyGateway;
use App\Models\Gateway;
use App\Models\GatewayType;
use App\Models\Payment;
use App\Models\PaymentHash;
use App\PaymentDrivers\RevolutPaymentDriver;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\MockAccountData;
use Tests\TestCase;

/** Revolut refunds, with Http faked. */
class RevolutRefundTest extends TestCase
{
    use DatabaseTransactions;
    use MockAccountData;

    private RevolutPaymentDriver $driver;

    private CompanyGateway $company_gateway;

    private PaymentHash $payment_hash;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeTestData();
    }

    public function testCompletedRefundIsReportedAsSuccessful(): void
    {
        $payment = $this->paidPayment();

        Http::fake(['*/api/orders/order_1/refund' => Http::response($this->refundOrder('refund_1', 'completed', 2510))]);

        $result = $this->driver->refund($payment, 25.10);

        $this->assertTrue($result['success']);
        $this->assertSame('refund_1', $result['transaction_reference']);
        $this->assertSame([], $this->driver->pendingRefunds($payment->fresh()));
    }

    #[DataProvider('unfinishedStates')]
    public function testUnfinishedRefundIsNotReportedAsSuccessful(string $state): void
    {
        $payment = $this->paidPayment();

        Http::fake(['*/api/orders/order_1/refund' => Http::response($this->refundOrder('refund_1', $state, 2510))]);

        $result = $this->driver->refund($payment, 25.10);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('refund_1', $result['description']);
        $this->assertEquals(['refund_1' => 25.10], $this->driver->pendingRefunds($payment->fresh()));
    }

    public static function unfinishedStates(): array
    {
        return [['pending'], ['processing'], ['authorised']];
    }

    #[DataProvider('failedStates')]
    public function testFailedRefundIsReportedAsAFailureAndNotKept(string $state): void
    {
        $payment = $this->paidPayment();

        Http::fake(['*/api/orders/order_1/refund' => Http::response($this->refundOrder('refund_1', $state, 2510))]);

        $result = $this->driver->refund($payment, 25.10);

        $this->assertFalse($result['success']);
        $this->assertSame([], $this->driver->pendingRefunds($payment->fresh()));
    }

    public static function failedStates(): array
    {
        return [['failed'], ['cancelled']];
    }

    public function testRefundWaitingOnRevolutIsNotedOnThePayment(): void
    {
        $payment = $this->paidPayment();

        Http::fake(['*/api/orders/order_1/refund' => Http::response($this->refundOrder('refund_1', 'pending', 2510))]);

        $this->driver->refund($payment, 25.10);

        $this->assertStringContainsString('Revolut refund refund_1', (string) $payment->fresh()->private_notes);
    }

    public function testRefundIsTaggedAsSentFromInvoiceNinja(): void
    {
        $payment = $this->paidPayment();

        Http::fake(['*/api/orders/order_1/refund' => Http::response($this->refundOrder('refund_1', 'completed', 2510))]);

        $this->driver->refund($payment, 25.10);

        Http::assertSent(fn (Request $request) => str_contains((string) $request['description'], RevolutPaymentDriver::REFUND_TAG));
    }

    public function testRefundBeyondWhatIsLeftAfterRefundsStillWaitingOnRevolutIsRefused(): void
    {
        $payment = $this->paidPayment();

        Http::fake(['*/api/orders/order_1/refund' => Http::response($this->refundOrder('refund_1', 'pending', 8000))]);
        $this->driver->refund($payment, 80.00);

        Http::fake();

        $result = $this->driver->refund($payment->fresh(), 30.00);

        $this->assertFalse($result['success']);
        Http::assertNothingSent();
    }

    public function testRefundWaitingOnRevolutIsNotRecordedByInvoiceNinja(): void
    {
        $payment = $this->paidPayment();

        Http::fake(['*/api/orders/order_1/refund' => Http::response($this->refundOrder('refund_1', 'pending', 2510))]);

        try {
            $payment->refund(['amount' => 25.10, 'gateway_refund' => true, 'date' => now()->format('Y-m-d')]);
            $this->fail('Expected PaymentRefundFailed');
        } catch (PaymentRefundFailed $e) {
            $this->assertStringContainsString('refund_1', $e->getMessage());
        }

        $payment = $payment->fresh();
        $this->assertEquals(0, $payment->refunded);
        $this->assertSame(Payment::STATUS_COMPLETED, $payment->status_id);
    }

    private function refundOrder(string $id, string $state, int $amount): array
    {
        return [
            'id' => $id,
            'type' => 'refund',
            'state' => $state,
            'amount' => $amount,
            'currency' => $this->client->getCurrencyCode(),
            'related_order_id' => 'order_1',
        ];
    }

    private function paidPayment(): Payment
    {
        $this->buildDriver(100.00);

        return $this->driver->recordOrder([
            'id' => 'order_1',
            'state' => 'completed',
            'amount' => 10000,
            'currency' => $this->client->getCurrencyCode(),
        ]);
    }

    private function buildDriver(float $amount_with_fee): void
    {
        $gateway = Gateway::where('provider', 'Revolut')->firstOrFail();

        $this->company_gateway = new CompanyGateway();
        $this->company_gateway->company_id = $this->company->id;
        $this->company_gateway->user_id = $this->user->id;
        $this->company_gateway->gateway_key = $gateway->key;
        $this->company_gateway->setConfig(['apiKey' => 'sk_test', 'signingSecret' => 'wsk_test_secret', 'testMode' => true]);
        $this->company_gateway->save();

        $this->payment_hash = PaymentHash::create([
            'company_id' => $this->company->id,
            'hash' => str()->random(32),
            'fee_invoice_id' => $this->invoice->id,
            'data' => json_decode(json_encode([
                'amount_with_fee' => $amount_with_fee,
                'invoices' => [],
                'order_id' => 'order_1',
                'gateway_type_id' => GatewayType::HOSTED_PAGE,
            ])),
        ]);

        $this->driver = new RevolutPaymentDriver($this->company_gateway, $this->client, null);
        $this->driver->setPaymentHash($this->payment_hash);
        $this->driver->setPaymentMethod(GatewayType::HOSTED_PAGE);
    }
}

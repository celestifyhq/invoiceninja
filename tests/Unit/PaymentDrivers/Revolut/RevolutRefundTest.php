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
use App\Models\Invoice;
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

    public function testCompletedRefundIsRecordedWhenRevolutsWebhookArrives(): void
    {
        [$payment, $invoice] = $this->paidInvoices([100.00]);
        $this->startRefund($payment, 'refund_1', 25.10);

        Http::fake(['*/api/orders/refund_1' => Http::response($this->refundOrder('refund_1', 'completed', 2510))]);

        $this->postSignedWebhook($this->event('ORDER_COMPLETED', 'refund_1'))->assertOk();

        $payment = $payment->fresh();
        $this->assertEquals(25.10, $payment->refunded);
        $this->assertSame(Payment::STATUS_PARTIALLY_REFUNDED, $payment->status_id);
        $this->assertEquals(25.10, $invoice[0]->fresh()->balance);
        $this->assertSame([], $this->driver->pendingRefunds($payment));
    }

    public function testRepeatedWebhookRecordsTheRefundOnce(): void
    {
        [$payment] = $this->paidInvoices([100.00]);
        $this->startRefund($payment, 'refund_1', 25.10);

        Http::fake(['*/api/orders/refund_1' => Http::response($this->refundOrder('refund_1', 'completed', 2510))]);

        $this->postSignedWebhook($this->event('ORDER_COMPLETED', 'refund_1'))->assertOk();
        $this->postSignedWebhook($this->event('ORDER_COMPLETED', 'refund_1'))->assertOk();

        $this->assertEquals(25.10, $payment->fresh()->refunded);
    }

    #[DataProvider('failedStates')]
    public function testRefundRevolutDidNotCompleteIsNotRecorded(string $state): void
    {
        [$payment] = $this->paidInvoices([100.00]);
        $this->startRefund($payment, 'refund_1', 25.10);

        Http::fake(['*/api/orders/refund_1' => Http::response($this->refundOrder('refund_1', $state, 2510))]);

        $this->postSignedWebhook($this->event('ORDER_FAILED', 'refund_1'))->assertOk();

        $payment = $payment->fresh();
        $this->assertEquals(0, $payment->refunded);
        $this->assertSame([], $this->driver->pendingRefunds($payment));
        $this->assertStringContainsString("Revolut did not complete refund refund_1 ({$state})", (string) $payment->private_notes);
    }

    #[DataProvider('refundFailureEvents')]
    public function testRefundRevolutDeclinedOrFailedIsNotRecordedOrKeptPending(string $event, string $reason): void
    {
        [$payment] = $this->paidInvoices([100.00]);
        $this->startRefund($payment, 'refund_1', 25.10);

        Http::fake(['*/api/orders/refund_1' => Http::response($this->refundOrder('refund_1', 'processing', 2510))]);

        $this->postSignedWebhook($this->event($event, 'refund_1'))->assertOk();

        $payment = $payment->fresh();
        $this->assertEquals(0, $payment->refunded);
        $this->assertSame([], $this->driver->pendingRefunds($payment));
        $this->assertStringContainsString("Revolut did not complete refund refund_1 ({$reason})", (string) $payment->private_notes);
    }

    #[DataProvider('refundFailureEvents')]
    public function testRefundCompletedBeforeAStaleFailureEventIsRecorded(string $event): void
    {
        [$payment] = $this->paidInvoices([100.00]);
        $this->startRefund($payment, 'refund_1', 25.10);

        Http::fake(['*/api/orders/refund_1' => Http::response($this->refundOrder('refund_1', 'completed', 2510))]);

        $this->postSignedWebhook($this->event($event, 'refund_1'))->assertOk();

        $this->assertEquals(25.10, $payment->fresh()->refunded);
    }

    public static function refundFailureEvents(): array
    {
        return [
            'declined' => ['ORDER_PAYMENT_DECLINED', 'declined'],
            'failed' => ['ORDER_PAYMENT_FAILED', 'failed'],
        ];
    }

    public function testWebhookIsIgnoredWhileRevolutIsStillProcessingTheRefund(): void
    {
        [$payment] = $this->paidInvoices([100.00]);
        $this->startRefund($payment, 'refund_1', 25.10);

        Http::fake(['*/api/orders/refund_1' => Http::response($this->refundOrder('refund_1', 'processing', 2510))]);

        $this->postSignedWebhook($this->event('ORDER_AUTHORISED', 'refund_1'))->assertOk();

        $payment = $payment->fresh();
        $this->assertEquals(0, $payment->refunded);
        $this->assertEquals(['refund_1' => 25.10], $this->driver->pendingRefunds($payment));
    }

    public function testPartialRefundOfAPaymentForSeveralInvoicesIsLeftToTheMerchant(): void
    {
        [$payment] = $this->paidInvoices([60.00, 40.00]);
        $this->startRefund($payment, 'refund_1', 25.10);

        Http::fake(['*/api/orders/refund_1' => Http::response($this->refundOrder('refund_1', 'completed', 2510))]);

        $this->postSignedWebhook($this->event('ORDER_COMPLETED', 'refund_1'))->assertOk();

        $payment = $payment->fresh();
        $this->assertEquals(0, $payment->refunded);
        $this->assertSame([], $this->driver->pendingRefunds($payment));
        $this->assertStringContainsString('apply it to the invoices', (string) $payment->private_notes);
    }

    public function testFullRefundOfAPaymentForSeveralInvoicesIsRecordedOnEachInvoice(): void
    {
        [$payment, $invoices] = $this->paidInvoices([60.00, 40.00]);
        $this->startRefund($payment, 'refund_1', 100.00);

        Http::fake(['*/api/orders/refund_1' => Http::response($this->refundOrder('refund_1', 'completed', 10000))]);

        $this->postSignedWebhook($this->event('ORDER_COMPLETED', 'refund_1'))->assertOk();

        $payment = $payment->fresh();
        $this->assertEquals(100.00, $payment->refunded);
        $this->assertSame(Payment::STATUS_REFUNDED, $payment->status_id);
        $this->assertEquals(60.00, $invoices[0]->fresh()->balance);
        $this->assertEquals(40.00, $invoices[1]->fresh()->balance);
    }

    public function testRefundMadeInTheRevolutDashboardIsRecorded(): void
    {
        [$payment, $invoices] = $this->paidInvoices([100.00]);

        Http::fake(['*/api/orders/refund_9' => Http::response($this->refundOrder('refund_9', 'completed', 4000, 'Customer asked'))]);

        $this->postSignedWebhook($this->event('ORDER_COMPLETED', 'refund_9'))->assertOk();
        $this->postSignedWebhook($this->event('ORDER_COMPLETED', 'refund_9'))->assertOk();

        $payment = $payment->fresh();
        $this->assertEquals(40.00, $payment->refunded);
        $this->assertEquals(40.00, $invoices[0]->fresh()->balance);
        $this->assertSame('dashboard', $payment->meta->revolut_refunds->refund_9->source);
    }

    public function testDashboardRefundOfAnotherGatewaysPaymentIsIgnored(): void
    {
        [$payment] = $this->paidInvoices([100.00]);

        $order = $this->refundOrder('refund_9', 'completed', 4000);
        $order['related_order_id'] = 'someone_elses_order';
        Http::fake(['*/api/orders/refund_9' => Http::response($order)]);

        $this->postSignedWebhook($this->event('ORDER_COMPLETED', 'refund_9'))->assertOk();

        $this->assertEquals(0, $payment->fresh()->refunded);
    }

    public function testDashboardRefundOfMoreThanIsLeftIsNotRecorded(): void
    {
        [$payment] = $this->paidInvoices([100.00]);
        $payment->refunded = 80;
        $payment->saveQuietly();

        Http::fake(['*/api/orders/refund_9' => Http::response($this->refundOrder('refund_9', 'completed', 4000))]);

        $this->postSignedWebhook($this->event('ORDER_COMPLETED', 'refund_9'))->assertOk();

        $payment = $payment->fresh();
        $this->assertEquals(80, $payment->refunded);
        $this->assertStringContainsString('more than is left to refund', (string) $payment->private_notes);
    }

    public function testInvoiceNinjaRefundNotYetKeptOnThePaymentIsRetriedLater(): void
    {
        [$payment] = $this->paidInvoices([100.00]);

        Http::fake(['*/api/orders/refund_9' => Http::response($this->refundOrder('refund_9', 'completed', 4000, 'Refund P-1 ' . RevolutPaymentDriver::REFUND_TAG))]);

        $this->postSignedWebhook($this->event('ORDER_COMPLETED', 'refund_9'))->assertStatus(500);

        $this->assertEquals(0, $payment->fresh()->refunded);
    }

    public function testUnfinishedDashboardRefundIsNotRecorded(): void
    {
        [$payment] = $this->paidInvoices([100.00]);

        Http::fake(['*/api/orders/refund_9' => Http::response($this->refundOrder('refund_9', 'processing', 4000))]);

        $this->postSignedWebhook($this->event('ORDER_COMPLETED', 'refund_9'))->assertOk();

        $payment = $payment->fresh();
        $this->assertEquals(0, $payment->refunded);
        $this->assertSame([], $this->driver->pendingRefunds($payment));
    }

    public function testRefundCountsWhatWasRefundedSinceThePaymentWasLoaded(): void
    {
        $payment = $this->paidPayment();

        $elsewhere = Payment::find($payment->id);
        $elsewhere->refunded = 80;
        $elsewhere->saveQuietly();

        Http::fake();

        $this->assertFalse($this->driver->refund($payment, 30.00)['success']);
        Http::assertNothingSent();
    }

    public function testCompletedRefundOfMoreThanIsLeftIsNotRecorded(): void
    {
        [$payment] = $this->paidInvoices([100.00]);
        $this->startRefund($payment, 'refund_1', 40.00);

        // Recorded in Invoice Ninja without the gateway in the meantime.
        $elsewhere = Payment::find($payment->id);
        $elsewhere->refunded = 80;
        $elsewhere->saveQuietly();

        Http::fake(['*/api/orders/refund_1' => Http::response($this->refundOrder('refund_1', 'completed', 4000))]);

        $this->postSignedWebhook($this->event('ORDER_COMPLETED', 'refund_1'))->assertOk();

        $payment = $payment->fresh();
        $this->assertEquals(80, $payment->refunded);
        $this->assertSame([], $this->driver->pendingRefunds($payment));
        $this->assertStringContainsString('more than is left to refund', (string) $payment->private_notes);
    }

    public function testRefundOfADeletedPaymentIsNotRecorded(): void
    {
        [$payment] = $this->paidInvoices([100.00]);
        $this->startRefund($payment, 'refund_1', 25.10);

        $payment->is_deleted = true;
        $payment->saveQuietly();

        Http::fake(['*/api/orders/refund_1' => Http::response($this->refundOrder('refund_1', 'completed', 2510))]);

        $this->postSignedWebhook($this->event('ORDER_COMPLETED', 'refund_1'))->assertOk();

        $payment = $payment->fresh();
        $this->assertEquals(0, $payment->refunded);
        $this->assertStringContainsString('deleted', (string) $payment->private_notes);
    }

    public function testRefundOfAPaymentWithNoInvoicesIsRecordedOnThePayment(): void
    {
        $payment = $this->paidPayment();
        $this->startRefund($payment, 'refund_1', 25.10);

        Http::fake(['*/api/orders/refund_1' => Http::response($this->refundOrder('refund_1', 'completed', 2510))]);

        $this->postSignedWebhook($this->event('ORDER_COMPLETED', 'refund_1'))->assertOk();

        $this->assertEquals(25.10, $payment->fresh()->refunded);
    }

    private function startRefund(Payment $payment, string $refund_id, float $amount): void
    {
        Http::fake(['*/api/orders/order_1/refund' => Http::response($this->refundOrder($refund_id, 'pending', $this->driver->convertToRevolutAmount($amount)))]);

        $this->assertFalse($this->driver->refund($payment, $amount)['success']);

        // Later fakes must not answer with this response.
        Http::swap(new \Illuminate\Http\Client\Factory());
    }

    private function event(string $event, string $order_id): string
    {
        return json_encode(['event' => $event, 'order_id' => $order_id]);
    }

    private function postSignedWebhook(string $body)
    {
        $timestamp = (string) (int) (microtime(true) * 1000);

        return $this->call('POST', route('payment_webhook', [
            'company_key' => $this->company->company_key,
            'company_gateway_id' => $this->company_gateway->hashed_id,
        ]), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_REVOLUT_REQUEST_TIMESTAMP' => $timestamp,
            'HTTP_REVOLUT_SIGNATURE' => 'v1=' . hash_hmac('sha256', "v1.{$timestamp}.{$body}", 'wsk_test_secret'),
        ], $body);
    }

    /**
     * @return array{0: Payment, 1: array<int, Invoice>}
     */
    private function paidInvoices(array $amounts): array
    {
        $invoices = array_map(fn (float $amount) => Invoice::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'client_id' => $this->client->id,
            'amount' => $amount,
            'balance' => $amount,
            'paid_to_date' => 0,
            'status_id' => Invoice::STATUS_SENT,
        ]), $amounts);

        $total = array_sum($amounts);

        $this->buildDriver($total, array_map(fn (Invoice $invoice) => [
            'invoice_id' => $invoice->hashed_id,
            'amount' => (float) $invoice->amount,
        ], $invoices), $invoices[0]->id);

        $payment = $this->driver->recordOrder([
            'id' => 'order_1',
            'state' => 'completed',
            'amount' => $this->driver->convertToRevolutAmount($total),
            'currency' => $this->client->getCurrencyCode(),
        ]);

        return [$payment, $invoices];
    }

    private function refundOrder(string $id, string $state, int $amount, string $description = ''): array
    {
        return [
            'id' => $id,
            'type' => 'refund',
            'state' => $state,
            'amount' => $amount,
            'description' => $description,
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

    private function buildDriver(float $amount_with_fee, array $invoices = [], ?int $fee_invoice_id = null): void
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
            'fee_invoice_id' => $fee_invoice_id ?? $this->invoice->id,
            'data' => json_decode(json_encode([
                'amount_with_fee' => $amount_with_fee,
                'invoices' => $invoices,
                'order_id' => 'order_1',
                'gateway_type_id' => GatewayType::HOSTED_PAGE,
            ])),
        ]);

        $this->driver = new RevolutPaymentDriver($this->company_gateway, $this->client, null);
        $this->driver->setPaymentHash($this->payment_hash);
        $this->driver->setPaymentMethod(GatewayType::HOSTED_PAGE);
    }
}

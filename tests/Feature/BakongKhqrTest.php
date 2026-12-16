<?php

namespace Tests\Feature;

use App\Models\KhqrCode;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\User;
use App\Support\Khqr;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\InteractsWithCatalog;
use Tests\Feature\Concerns\InteractsWithOrders;
use Tests\TestCase;

/** Bakong KHQR: a QR per order, Bakong is asked whether it was paid, the order confirms by itself. */
class BakongKhqrTest extends TestCase
{
    use RefreshDatabase, InteractsWithCatalog, InteractsWithOrders;

    private const ACCOUNT = 'gammax@aclb';

    private int $variantId;

    private const HASH = 'a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6e7f8a9b0c1d2e3f4a5b6c7d8e9f0a1b2';

    /** The fake Bakong: md5 => transaction of the QRs paid so far */
    private array $paidQrs = [];

    private ?int $refuseWith = null;

    /** The MD5 list answer says "SUCCESS" without the transaction details */
    private bool $listWithoutDetails = false;

    /** This token may not use the MD5 list (HTTP 403), but single QRs work */
    private bool $listRefused = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();

        config([
            'shop.free_shipping_over'        => 50,
            'shop.zones.capital'             => ['shipping_fee' => 2, 'cod_fee' => 1, 'delivery_days' => '1-3'],
            'shop.payment_methods'           => ['khqr', 'cod'],
            'shop.free_shipping_for_prepaid' => false,
            'shop.khqr.currency'             => 'KHR',
            'shop.khqr.khr_per_usd'          => 4100,
            'shop.khqr.pay_within_hours'     => 24,
            'bakong.base_url'                => 'https://api-bakong.nbc.gov.kh',
            'bakong.token'                   => 'test-token',
            'bakong.account_id'              => self::ACCOUNT,
            'bakong.account_info'            => null,
            'bakong.acquiring_bank'          => null,
            'bakong.currencies'              => ['USD', 'KHR'],
            'bakong.merchant_name'           => 'GAMMAX',
            'bakong.merchant_city'           => 'Phnom Penh',
            'bakong.qr_minutes'              => 15,
            'bakong.check_every'             => 0,   // tests ask Bakong whenever they want (one test checks the 30 s gap)
            'bakong.daily_limit'             => 100,
            'bakong.reserve'                 => 10,
        ]);

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if ($this->refuseWith) {
                return Http::response(['responseCode' => 1, 'errorCode' => 6, 'responseMessage' => 'Unauthorized'], $this->refuseWith);
            }
            if (str_ends_with($request->url(), '/v1/check_bakong_account')) {
                return Http::response(['responseCode' => 0, 'responseMessage' => 'Account ID exists', 'errorCode' => null, 'data' => null]);
            }
            if ($this->listRefused && str_ends_with($request->url(), '/v1/check_transaction_by_md5_list')) {
                return Http::response(['responseCode' => 1, 'errorCode' => 6, 'responseMessage' => 'Forbidden'], 403);
            }
            if (str_ends_with($request->url(), '/v1/check_transaction_by_md5_list')) {
                return Http::response(['responseCode' => 0, 'responseMessage' => 'Success', 'errorCode' => null, 'data' => array_map(
                    fn (string $md5) => isset($this->paidQrs[$md5])
                        ? ['md5' => $md5, 'status' => 'SUCCESS', 'message' => 'Success', 'data' => $this->listWithoutDetails ? null : $this->paidQrs[$md5]]
                        : ['md5' => $md5, 'status' => 'NOT_FOUND', 'message' => 'Transaction not found', 'data' => null],
                    $request->data()
                )]);
            }

            $tx = $this->paidQrs[$request['md5']] ?? null;

            return $tx
                ? Http::response(['responseCode' => 0, 'responseMessage' => 'Success', 'errorCode' => null, 'data' => $tx])
                : Http::response(['responseCode' => 1, 'responseMessage' => 'Transaction could not be found. Please check and try again.', 'errorCode' => 1, 'data' => null]);
        });

        // $19.99 + $2 delivery = $21.99 (90,200 riel)
        $this->variantId = $this->firstVariantId($this->makeProduct([], [['price' => 19.99, 'stock_quantity' => 5]]));
    }

    private function placeKhqr(?User $user = null): string
    {
        $user ??= $this->actingAsRole('customer');
        $address = $this->makeAddress($user);

        return $this->postJson('/api/v1/orders', $this->checkout($address->id, [[$this->variantId, 1]], ['payment_method' => 'khqr']))
            ->assertCreated()
            ->json('data.number');
    }

    private function qr(string $number, string $currency = 'USD'): KhqrCode
    {
        $this->postJson("/api/v1/orders/{$number}/khqr", ['currency' => $currency])->assertOk();

        return Order::where('number', $number)->first()->khqrCodes()->latest('id')->first();
    }

    /** Bakong says this QR was paid (as asked, unless changed). */
    private function paid(KhqrCode $code, array $changes = []): void
    {
        $this->paidQrs[$code->md5] = $changes + [
            'hash'               => self::HASH,
            'fromAccountId'      => 'dara_sok@abaa',
            'toAccountId'        => self::ACCOUNT,
            'currency'           => $code->currency,
            'amount'             => (float) $code->amount,
            'description'        => '',
            'createdDateMs'      => now()->getTimestampMs(),
            'acknowledgedDateMs' => now()->getTimestampMs(),
        ];
    }

    /** "00" => "01", "54" => "21.99", "62" => [...]: the KHQR fields, one level deep. */
    private function fields(string $qr): array
    {
        $out = [];
        for ($i = 0; $i < strlen($qr);) {
            $tag = substr($qr, $i, 2);
            $length = (int) substr($qr, $i + 2, 2);
            $out[$tag] = substr($qr, $i + 4, $length);
            $i += 4 + $length;
        }

        return $out;
    }

    public function test_the_builder_makes_valid_khqr_strings(): void
    {
        // Sample from the Bakong KHQR documentation
        $this->assertTrue(Khqr::isValid('00020101021229180014jonhsmith@nbcq520459995303116540750000.05802KH5910Jonh Smith6010Phnom Penh62150211855123456789917001316257134678276304A96B'));

        $built = Khqr::individual([
            'account_id'    => self::ACCOUNT,
            'merchant_name' => 'GAMMAX',
            'merchant_city' => 'Phnom Penh',
            'currency'      => 'USD',
            'amount'        => 2599.9,
            'bill_number'   => 'GMX-261128-7KQ2',
            'created_at_ms' => 1764300000000,
            'expires_at_ms' => 1764300900000,
        ]);

        $this->assertTrue(Khqr::isValid($built['qr']));
        $this->assertSame(md5($built['qr']), $built['md5']);

        $f = $this->fields($built['qr']);
        $this->assertSame('12', $f['01']);                                   // dynamic: has an amount
        $this->assertSame('00' . sprintf('%02d', strlen(self::ACCOUNT)) . self::ACCOUNT, $f['29']);
        $this->assertSame('840', $f['53']);
        $this->assertSame('2599.9', $f['54']);
        $this->assertSame('GAMMAX', $f['59']);
        $this->assertSame('0115GMX-261128-7KQ2', $f['62']);
        $this->assertSame('00131764300000000' . '01131764300900000', $f['99']);

        $riel = Khqr::individual([
            'account_id'    => self::ACCOUNT,
            'merchant_name' => 'GAMMAX',
            'merchant_city' => 'Phnom Penh',
            'currency'      => 'KHR',
            'amount'        => 90200,
            'created_at_ms' => 1764300000000, 
            'expires_at_ms' => 1764300900000,
        ]);
        $this->assertTrue(Khqr::isValid($riel['qr']));
        $this->assertSame('116', $this->fields($riel['qr'])['53']);
        $this->assertSame('90200', $this->fields($riel['qr'])['54']);

        // A bank account (ACLEDA style): shared ID + account number + bank, as in the bank's own KHQR
        $bank = Khqr::individual([
            'account_id'          => 'khqr@aclb',
            'account_information' => '85500011122',
            'acquiring_bank'      => 'ACLEDA',
            'merchant_name'       => 'GAMMAX',
            'merchant_city'       => 'Phnom Penh',
            'currency'            => 'KHR',
            'amount'              => 400,
            'created_at_ms'       => 1764300000000,
            'expires_at_ms'       => 1764300900000,
        ]);
        $this->assertTrue(Khqr::isValid($bank['qr']));
        $this->assertSame('0009khqr@aclb' . '011185500011122' . '0206ACLEDA', $this->fields($bank['qr'])['29']);
    }

    public function test_settings_tell_the_storefront_the_qr_is_automatic(): void
    {
        $this->getJson('/api/v1/settings')
            ->assertOk()
            ->assertJsonPath('data.khqr.dynamic', true)
            ->assertJsonPath('data.khqr.currencies', ['USD', 'KHR']);

        config(['bakong.currencies' => ['KHR']]);
        $this->getJson('/api/v1/settings')->assertJsonPath('data.khqr.currencies', ['KHR']);

        config(['bakong.token' => null]);
        $this->getJson('/api/v1/settings')->assertJsonPath('data.khqr.dynamic', false);
    }

    public function test_customer_gets_a_qr_with_the_amount_in_dollars_or_riel(): void
    {
        $number = $this->placeKhqr();

        $usd = $this->postJson("/api/v1/orders/{$number}/khqr", ['currency' => 'USD'])
            ->assertOk()
            ->assertJsonPath('data.currency', 'USD')
            ->assertJsonPath('data.amount', 21.99)
            ->assertJsonPath('data.bill_number', $number)
            ->assertJsonPath('data.paid', false)
            ->json('data');
        $this->assertTrue(Khqr::isValid($usd['qr']));
        $this->assertSame('21.99', $this->fields($usd['qr'])['54']);
        $this->assertEqualsWithDelta(now()->addMinutes(15)->timestamp, strtotime($usd['expires_at']), 2);

        // Asking again gives the same QR (it is still fresh)
        $this->postJson("/api/v1/orders/{$number}/khqr", ['currency' => 'USD'])->assertJsonPath('data.qr', $usd['qr']);

        $this->postJson("/api/v1/orders/{$number}/khqr", ['currency' => 'KHR'])
            ->assertOk()
            ->assertJsonPath('data.currency', 'KHR')
            ->assertJsonPath('data.amount', 90200)
            ->assertJsonPath('data.exchange_rate', 4100);

        // The order shows what the customer is asked now
        $this->getJson("/api/v1/orders/{$number}")
            ->assertJsonPath('data.payment_currency', 'KHR')
            ->assertJsonPath('data.payment_amount', 90200);

        // Expired: a new QR
        $this->travel(16)->minutes();
        $again = $this->postJson("/api/v1/orders/{$number}/khqr", ['currency' => 'USD'])->json('data.qr');
        $this->assertNotSame($usd['qr'], $again);
        $this->assertSame(3, KhqrCode::count());

        // Making a QR does not ask Bakong anything
        Http::assertNothingSent();
    }

    public function test_paid_in_dollars_the_order_confirms_by_itself(): void
    {
        $number = $this->placeKhqr();
        $code = $this->qr($number, 'USD');

        // Not paid yet
        $this->postJson("/api/v1/orders/{$number}/khqr/check")
            ->assertOk()
            ->assertJsonPath('data.status', 'unpaid')
            ->assertJsonPath('data.order.status', Order::PENDING);

        $this->paid($code);
        $this->postJson("/api/v1/orders/{$number}/khqr/check")
            ->assertOk()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.order.status', Order::CONFIRMED)
            ->assertJsonPath('data.order.payment_status', Order::PAYMENT_PAID)
            ->assertJsonPath('data.order.amount_paid', 21.99);

        $payment = Payment::sole();
        $this->assertSame(Payment::SOURCE_BAKONG, $payment->source);
        $this->assertSame('bakong', $payment->provider);
        $this->assertSame('khqr', $payment->method);
        $this->assertSame(self::HASH, $payment->reference);
        $this->assertSame('dara_sok@abaa', $payment->payer_account);
        $this->assertNotNull($code->fresh()->paid_at);

        Http::assertSent(fn (Request $r) => $r->url() === 'https://api-bakong.nbc.gov.kh/v1/check_transaction_by_md5'
            && $r['md5'] === $code->md5
            && $r->hasHeader('Authorization', 'Bearer test-token'));

        // Checking again changes nothing
        $this->travel(5)->seconds();
        $this->postJson("/api/v1/orders/{$number}/khqr/check")->assertJsonPath('data.status', 'paid');
        $this->assertSame(1, Payment::count());

        // Paid: no more QR
        $this->postJson("/api/v1/orders/{$number}/khqr", ['currency' => 'USD'])->assertUnprocessable();
    }

    public function test_paid_in_riel_counts_as_the_full_amount(): void
    {
        $number = $this->placeKhqr();
        $code = $this->qr($number, 'KHR');
        $this->paid($code);

        $this->postJson("/api/v1/orders/{$number}/khqr/check")
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.order.payment_status', Order::PAYMENT_PAID);

        $payment = Payment::sole();
        $this->assertSame('KHR', $payment->currency);
        $this->assertEquals(90200, $payment->amount_received);
        $this->assertEquals(4100, $payment->exchange_rate);
        $this->assertEquals(21.99, $payment->amount);
    }

    public function test_a_payment_that_does_not_match_the_qr_is_left_for_staff(): void
    {
        $number = $this->placeKhqr();
        $code = $this->qr($number, 'USD');
        $this->paid($code, ['amount' => 1.00]);

        $this->postJson("/api/v1/orders/{$number}/khqr/check")
            ->assertJsonPath('data.status', 'problem')
            ->assertJsonPath('data.order.status', Order::PENDING);

        $order = Order::where('number', $number)->first();
        $this->assertSame(Order::PAYMENT_SUBMITTED, $order->payment_status); // in the staff "payment to check" list
        $this->assertSame(0, Payment::count());
        $this->assertStringContainsString('the QR asked 21.99', $code->fresh()->problem);

        // Staff see why on the order page
        $this->actingAsRole('staff');
        $this->getJson("/api/v1/admin/orders/{$number}")
            ->assertOk()
            ->assertJsonPath('data.payment_status', Order::PAYMENT_SUBMITTED)
            ->assertJsonPath('data.khqr_problems.0.payer_account', 'dara_sok@abaa');

        // Wrong account or currency: same
        $other = $this->placeKhqr();
        $this->paid($this->qr($other, 'USD'), ['toAccountId' => 'someone@wing', 'hash' => 'ffff']);
        $this->postJson("/api/v1/orders/{$other}/khqr/check")->assertJsonPath('data.status', 'problem');
        $this->assertSame(0, Payment::count());
    }

    public function test_one_bakong_transaction_pays_only_one_order(): void
    {
        $customer = $this->actingAsRole('customer');
        $first = $this->placeKhqr($customer);
        $second = $this->placeKhqr($customer);

        $this->paid($this->qr($first, 'USD'));
        $this->postJson("/api/v1/orders/{$first}/khqr/check")->assertJsonPath('data.status', 'paid');

        // Same transaction hash reported for the other QR
        $this->paid($this->qr($second, 'USD'));
        $this->postJson("/api/v1/orders/{$second}/khqr/check")->assertJsonPath('data.status', 'problem');

        $this->assertSame(1, Payment::count());
        $this->assertSame(Order::PENDING, Order::where('number', $second)->value('status'));
    }

    public function test_the_scheduler_confirms_orders_paid_while_the_page_was_closed(): void
    {
        $number = $this->placeKhqr();
        $this->paid($this->qr($number, 'USD'));

        // A brand new QR is left alone (nobody pays that fast): no request
        $this->artisan('orders:check-khqr')->assertSuccessful();
        Http::assertSentCount(0);

        $this->travel(4)->minutes();
        $this->artisan('orders:check-khqr')->expectsOutputToContain('Paid 1')->assertSuccessful();

        $this->assertSame(Order::CONFIRMED, Order::where('number', $number)->value('status'));
    }

    public function test_one_request_checks_every_waiting_qr(): void
    {
        $first = $this->placeKhqr();
        $firstCode = $this->qr($first, 'USD');
        $second = $this->placeKhqr();
        $secondCode = $this->qr($second, 'KHR');
        $this->paid($firstCode);

        // The second customer's page asks: one request covers both QRs, and the first order confirms too
        $this->postJson("/api/v1/orders/{$second}/khqr/check")->assertJsonPath('data.status', 'unpaid');

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/check_transaction_by_md5_list')
            && collect($r->data())->sort()->values()->all() === collect([$firstCode->md5, $secondCode->md5])->sort()->values()->all());
        $this->assertSame(Order::CONFIRMED, Order::where('number', $first)->value('status'));
        $this->assertNotNull($secondCode->fresh()->checked_at);
    }

    public function test_when_the_list_has_no_details_the_paid_qr_is_asked_alone(): void
    {
        $this->listWithoutDetails = true;
        $paidNumber = $this->placeKhqr();
        $this->paid($this->qr($paidNumber, 'USD'));
        $other = $this->placeKhqr();
        $this->qr($other, 'USD');

        $this->postJson("/api/v1/orders/{$other}/khqr/check")->assertJsonPath('data.status', 'unpaid');

        Http::assertSentCount(2); // the list, then the details of the paid one
        $this->assertSame(Order::CONFIRMED, Order::where('number', $paidNumber)->value('status'));
        $this->assertSame(self::HASH, Payment::sole()->reference);
    }

    public function test_when_the_md5_list_is_refused_each_qr_is_asked_on_its_own(): void
    {
        $this->listRefused = true;
        $other = $this->placeKhqr();
        $this->qr($other, 'KHR');
        $mine = $this->placeKhqr(); // signed in as this customer from here on
        $myCode = $this->qr($mine, 'USD');
        $this->paid($myCode);

        // The list is refused (403): both QRs are then asked one by one and the paid order confirms
        $this->postJson("/api/v1/orders/{$mine}/khqr/check")->assertJsonPath('data.status', 'paid');
        $this->assertSame(Order::CONFIRMED, Order::where('number', $mine)->value('status'));
        Http::assertSentCount(3);

        // From then on the list is not tried, and a page asks only about its own newest QR
        $next = $this->placeKhqr();
        $this->qr($next, 'KHR');
        $this->qr($next, 'USD');
        $this->postJson("/api/v1/orders/{$next}/khqr/check")->assertJsonPath('data.status', 'unpaid');
        Http::assertSentCount(4);
        $this->assertCount(1, Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/v1/check_transaction_by_md5_list')));
    }

    public function test_bakong_is_asked_at_most_every_30_seconds(): void
    {
        config(['bakong.check_every' => 30]);
        $number = $this->placeKhqr();
        $this->qr($number, 'USD');

        $this->postJson("/api/v1/orders/{$number}/khqr/check")->assertJsonPath('data.status', 'unpaid');
        $this->postJson("/api/v1/orders/{$number}/khqr/check")->assertJsonPath('data.status', 'unpaid');
        $this->travel(10)->seconds();
        $this->postJson("/api/v1/orders/{$number}/khqr/check")->assertJsonPath('data.status', 'unpaid');
        Http::assertSentCount(1);

        $this->travel(21)->seconds();
        $this->postJson("/api/v1/orders/{$number}/khqr/check");
        Http::assertSentCount(2);
    }

    public function test_the_daily_limit_is_never_passed(): void
    {
        config(['bakong.daily_limit' => 3, 'bakong.reserve' => 1]);
        $number = $this->placeKhqr();
        $code = $this->qr($number, 'USD');

        $this->postJson("/api/v1/orders/{$number}/khqr/check")->assertJsonPath('data.status', 'unpaid');
        $this->postJson("/api/v1/orders/{$number}/khqr/check")->assertJsonPath('data.status', 'unpaid');
        // 2 used, 1 kept in reserve: automatic checks stop, the customer can still tap "I've paid"
        $this->postJson("/api/v1/orders/{$number}/khqr/check")->assertJsonPath('data.status', 'unknown');
        Http::assertSentCount(2);

        // The reserve is for the last checks (and staff tools)
        $bakong = app(\App\Services\BakongClient::class);
        $this->assertNull($bakong->transactionByMd5($code->md5, priority: true));
        $this->assertSame(3, $bakong->callsLast24Hours());
        try {
            $bakong->transactionByMd5($code->md5, priority: true);
            $this->fail('The limit was passed.');
        } catch (\App\Exceptions\BakongException $e) {
            $this->assertStringContainsString('daily limit', $e->getMessage());
        }
        Http::assertSentCount(3);

        // 24 hours later the old requests no longer count
        $this->travel(24)->hours();
        $this->travel(1)->minutes();
        $this->assertSame(0, $bakong->callsLast24Hours());
        $this->assertTrue($bakong->canCheckAutomatically());
    }

    public function test_a_qr_checked_after_it_closed_is_not_asked_again(): void
    {
        $number = $this->placeKhqr();
        $this->qr($number, 'USD');

        // 15 minutes + 2 minutes grace: one last look, then never again
        $this->travel(18)->minutes();
        $this->artisan('orders:check-khqr')->assertSuccessful();
        Http::assertSentCount(1);
        $this->artisan('orders:check-khqr')->assertSuccessful();
        Http::assertSentCount(1);

        // Cancelling the overdue order costs no request either
        $this->travel(25)->hours();
        $this->artisan('orders:cancel-unpaid')->expectsOutput('Cancelled 1 unpaid order(s).')->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertSame(Order::CANCELLED, Order::where('number', $number)->value('status'));
    }

    public function test_bakong_not_answering_is_not_taken_as_unpaid(): void
    {
        $number = $this->placeKhqr();
        $this->qr($number, 'USD');
        $this->refuseWith = 401; // token expired / server IP refused

        $this->postJson("/api/v1/orders/{$number}/khqr/check")->assertOk()->assertJsonPath('data.status', 'unknown');

        // Past the deadline, but Bakong can't say it was not paid: the order is kept
        $this->travel(25)->hours();
        $this->artisan('orders:cancel-unpaid')->expectsOutput('Cancelled 0 unpaid order(s).')->assertSuccessful();
        $this->assertSame(Order::PENDING, Order::where('number', $number)->value('status'));

        // Bakong answers again: not paid -> cancelled, stock back
        $this->refuseWith = null;
        $this->artisan('orders:cancel-unpaid')->expectsOutput('Cancelled 1 unpaid order(s).')->assertSuccessful();
        $this->assertSame(Order::CANCELLED, Order::where('number', $number)->value('status'));
        $this->assertSame(5, ProductVariant::find($this->variantId)->stock_quantity);
    }

    public function test_paid_at_the_last_minute_is_confirmed_instead_of_cancelled(): void
    {
        $number = $this->placeKhqr();
        $this->paid($this->qr($number, 'USD'));

        $this->travel(25)->hours();
        $this->artisan('orders:cancel-unpaid')->expectsOutput('Cancelled 0 unpaid order(s).')->assertSuccessful();

        $this->assertSame(Order::CONFIRMED, Order::where('number', $number)->value('status'));
    }

    public function test_only_the_owner_gets_a_qr_and_only_for_an_order_waiting_for_money(): void
    {
        $number = $this->placeKhqr();

        $this->actingAsRole('customer');
        $this->postJson("/api/v1/orders/{$number}/khqr", ['currency' => 'USD'])->assertNotFound();
        $this->postJson("/api/v1/orders/{$number}/khqr/check")->assertNotFound();

        // Cash on delivery: no QR
        $user = $this->actingAsRole('customer');
        $cod = $this->postJson('/api/v1/orders', $this->checkout($this->makeAddress($user)->id, [[$this->variantId, 1]]))
            ->assertCreated()
            ->json('data.number');
        $this->postJson("/api/v1/orders/{$cod}/khqr", ['currency' => 'USD'])->assertUnprocessable();

        $this->postJson("/api/v1/orders/{$cod}/khqr", ['currency' => 'EUR'])->assertUnprocessable()->assertJsonValidationErrors('currency');
    }

    public function test_without_bakong_settings_the_static_qr_flow_stays(): void
    {
        config(['bakong.token' => null]);
        $number = $this->placeKhqr();

        $this->postJson("/api/v1/orders/{$number}/khqr", ['currency' => 'USD'])->assertNotFound();
        $this->postJson("/api/v1/orders/{$number}/payment")->assertOk()->assertJsonPath('data.payment_status', Order::PAYMENT_SUBMITTED);
        $this->artisan('orders:check-khqr')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_bakong_check_command_reports_the_token_and_account(): void
    {
        $payload = rtrim(strtr(base64_encode(json_encode(['exp' => now()->addDays(60)->timestamp])), '+/', '-_'), '=');
        config(['bakong.token' => "eyJhbGciOiJIUzI1NiJ9.{$payload}.signature"]);

        $this->artisan('bakong:check')
            ->expectsOutputToContain('Requests in the last 24 hours: 0 of 100')
            ->expectsOutputToContain('Token valid until')
            ->expectsOutputToContain('Bakong accepts requests from this server.')
            ->expectsOutputToContain('Account ' . self::ACCOUNT . ' exists.')
            ->assertSuccessful();

        $this->refuseWith = 403;
        $this->artisan('bakong:check')->expectsOutputToContain('Cambodian IP')->assertFailed();
    }

    public function test_bakong_check_tells_what_bakong_says_about_an_order(): void
    {
        $number = $this->placeKhqr();
        $this->paid($this->qr($number, 'USD'), ['fromAccountId' => 'friend@abaa']);

        $this->artisan('bakong:check', ['--order' => $number])
            ->expectsOutputToContain('PAID 21.99 USD from friend@abaa to ' . self::ACCOUNT)
            ->assertSuccessful();
        Http::assertSentCount(1);
    }

    public function test_a_bank_account_qr_ACLEDA_style(): void
    {
        config([
            'bakong.account_id'     => 'khqr@aclb',
            'bakong.account_info'   => '85500011122',
            'bakong.acquiring_bank' => 'ACLEDA',
            'bakong.currencies'     => ['KHR'],
        ]);
        $number = $this->placeKhqr();

        // Only the currencies of the account
        $this->postJson("/api/v1/orders/{$number}/khqr", ['currency' => 'USD'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('currency');

        $code = $this->qr($number, 'khr');
        $this->assertSame('0009khqr@aclb011185500011122' . '0206ACLEDA', $this->fields($code->qr)['29']);

        // Bakong may name the account itself instead of the shared ID: still the shop's money
        $this->paid($code, ['toAccountId' => '85500011122@aclb']);
        $this->postJson("/api/v1/orders/{$number}/khqr/check")->assertJsonPath('data.status', 'paid');
    }

    public function test_waiting_on_the_qr_page_does_not_block_the_i_have_paid_button(): void
    {
        $number = $this->placeKhqr();
        $this->qr($number);

        for ($i = 0; $i < 12; $i++) {
            $this->postJson("/api/v1/orders/{$number}/khqr/check")->assertOk();
        }

        $this->postJson("/api/v1/orders/{$number}/payment")->assertOk();
    }

    public function test_an_order_paid_a_moment_ago_is_confirmed_instead_of_cancelled_by_the_customer(): void
    {
        $number = $this->placeKhqr();
        $this->paid($this->qr($number));

        $this->postJson("/api/v1/orders/{$number}/cancel")->assertJsonValidationErrors('status');

        $order = Order::where('number', $number)->first();
        $this->assertSame(Order::CONFIRMED, $order->status);
        $this->assertSame(Order::PAYMENT_PAID, $order->payment_status);
    }

    public function test_money_sent_after_the_cancel_shows_up_to_refund(): void
    {
        $number = $this->placeKhqr();
        $code = $this->qr($number);
        $this->postJson("/api/v1/orders/{$number}/cancel")->assertOk();
        $this->paid($code);

        $this->travel(18)->minutes(); // the QR closed: one last look
        $this->artisan('orders:check-khqr')->expectsOutputToContain('Paid 1')->assertSuccessful();

        $this->assertSame(Order::CANCELLED, Order::where('number', $number)->value('status'));
        $this->assertSame(1, Order::needsRefund()->where('number', $number)->count());
        $this->assertSame(5, ProductVariant::find($this->variantId)->stock_quantity);
    }

    public function test_the_customer_can_cancel_when_bakong_does_not_answer(): void
    {
        $number = $this->placeKhqr();
        $this->qr($number);
        $this->refuseWith = 401;

        $this->postJson("/api/v1/orders/{$number}/cancel")->assertOk()->assertJsonPath('data.status', Order::CANCELLED);
    }
}

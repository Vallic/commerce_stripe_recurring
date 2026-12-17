<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_stripe_recurring\Kernel;

use Drupal\commerce_order\Adjustment;
use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\Entity\OrderItem;
use Drupal\commerce_order\Entity\OrderItemType;
use Drupal\commerce_order\Entity\OrderType;
use Drupal\commerce_payment\Entity\PaymentGateway;
use Drupal\commerce_price\Entity\Currency;
use Drupal\commerce_price\Price;
use Drupal\commerce_store\Entity\Store;
use Drupal\commerce_store\Entity\StoreType;
use Drupal\commerce_stripe_recurring\Conventions;
use Drupal\commerce_stripe_recurring\Plugin\Commerce\PaymentGateway\StripeSubscription;
use Drupal\commerce_stripe_recurring\RenewalOrders;
use Drupal\commerce_tax\Entity\TaxType;
use Drupal\KernelTests\KernelTestBase;
use Drupal\profile\Entity\Profile;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Stripe\Invoice;

/**
 * A renewal on a site that charges VAT through Commerce's tax module.
 *
 * The gateway sends Stripe the adjusted price, VAT in it, so what Stripe
 * collects for a renewal is a gross amount. The renewal order records that
 * amount as it is, and says which part of it is VAT, at the rate the
 * subscription order charged: an accounting system reading the renewal then
 * sees the same net and VAT as on the first order, and the order is paid in
 * full. Before 1.0.3 the renewal was refreshed on its second save, Commerce
 * added VAT to the gross amount again, and the order never balanced.
 */
#[Group('commerce_stripe_recurring')]
#[CoversClass(RenewalOrders::class)]
#[RunTestsInSeparateProcesses]
final class TaxedRenewalOrdersTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var string[]
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'options', 'path', 'path_alias',
    'entity_reference_revisions', 'address', 'state_machine', 'datetime',
    'commerce', 'commerce_price', 'commerce_store', 'commerce_product',
    'commerce_order', 'commerce_payment', 'commerce_tax', 'profile',
    'commerce_number_pattern', 'views',
    'commerce_stripe_recurring_test',
    'commerce_stripe_recurring',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('commerce_currency');
    $this->installEntitySchema('commerce_store');
    $this->installEntitySchema('commerce_order');
    $this->installEntitySchema('commerce_order_item');
    $this->installEntitySchema('commerce_payment');
    $this->installEntitySchema('profile');
    $this->installSchema('commerce_number_pattern', ['commerce_number_pattern_sequence']);
    $this->installConfig(['commerce_price', 'commerce_order', 'commerce_payment', 'commerce_tax']);

    Currency::create([
      'currencyCode' => 'EUR',
      'name' => 'Euro',
      'numericCode' => '978',
      'symbol' => '€',
      'fractionDigits' => 2,
    ])->save();
    // commerce_order's own configuration brings the default types.
    if (OrderItemType::load('default') === NULL) {
      OrderItemType::create([
        'id' => 'default',
        'label' => 'Default',
        'orderType' => 'default',
        'purchasableEntityType' => 'commerce_product_variation',
      ])->save();
    }
    if (OrderType::load('default') === NULL) {
      OrderType::create([
        'id' => 'default',
        'label' => 'Default',
        'workflow' => 'order_default',
        'refresh_mode' => 'customer',
        'refresh_frequency' => 30,
      ])->save();
    }
    PaymentGateway::create([
      'id' => 'stripe_subscription',
      'label' => 'Stripe',
      'plugin' => 'manual',
      'configuration' => [],
    ])->save();

    User::create(['uid' => 0, 'name' => ''])->save();
    User::create(['uid' => 1, 'name' => 'operator'])->save();

    // VAT as an EU seller charges it: prices before VAT, registered at home.
    TaxType::create([
      'id' => 'european_union_vat',
      'label' => 'EU VAT',
      'plugin' => 'european_union_vat',
      'configuration' => ['display_inclusive' => FALSE],
    ])->save();
    StoreType::create(['id' => 'online', 'label' => 'Online'])->save();
    Store::create([
      'type' => 'online',
      'uid' => 1,
      'name' => 'Example store',
      'mail' => 'billing@example.test',
      'address' => [
        'country_code' => 'HR',
        'locality' => 'Zagreb',
        'postal_code' => '10000',
        'address_line1' => 'Ilica 1',
      ],
      'default_currency' => 'EUR',
      'billing_countries' => ['HR'],
      'prices_include_tax' => FALSE,
      'tax_registrations' => ['HR'],
    ])->save();
  }

  /**
   * The renewal is what Stripe collected, VAT included in it, and paid.
   */
  public function testTheRenewalIsWhatStripeCollectedWithItsVatIncluded(): void {
    $subscription = $this->subscription('HR');
    $this->assertSame('62.49', $this->amount($subscription->getTotalPrice()), 'The subscription order is taxed: 49.99 and 25 % VAT.');

    $order = $this->renewals()->fromInvoice($subscription, $this->invoice([['Plan — yearly', 6249, 1]], 6249));

    $this->assertSame('62.49', $this->amount($order->getTotalPrice()), 'No VAT on top of the VAT Stripe collected.');
    $this->assertTrue($order->isPaid(), 'Paid in full, so whatever waits for a paid order hears of it.');
    [$item] = $order->getItems();
    $taxes = $item->getAdjustments(['tax']);
    $this->assertCount(1, $taxes);
    $this->assertTrue($taxes[0]->isIncluded());
    $this->assertSame('12.50', $this->amount($taxes[0]->getAmount()));
    $this->assertSame('0.25', $taxes[0]->getPercentage());
    $this->assertSame($this->subscriptionTax($subscription)->getSourceId(), $taxes[0]->getSourceId());
    $this->assertSame('49.99', $this->amount($item->getAdjustedTotalPrice(['tax'])->subtract($taxes[0]->getAmount())), 'Net, as on the first order.');
  }

  /**
   * Each line of a proration carries its own share of VAT.
   *
   * An upgrade mid-period is invoiced as a credit for the time left on the
   * old plan and a charge for the new one. Both are gross amounts.
   */
  public function testEachProrationLineCarriesItsVat(): void {
    $order = $this->renewals()->fromInvoice($this->subscription('HR'), $this->invoice([
      ['Unused time on Plan S', -3125, 1],
      ['Remaining time on Plan M', 9375, 1],
    ], 6250));

    $this->assertSame('62.50', $this->amount($order->getTotalPrice()));
    $this->assertTrue($order->isPaid());
    $taxes = array_map(fn($item): string => $this->amount($item->getAdjustments(['tax'])[0]->getAmount()), $order->getItems());
    $this->assertSame(['-6.25', '18.75'], $taxes);
  }

  /**
   * An untaxed subscription, reverse charged for instance, renews untaxed.
   */
  public function testAnUntaxedSubscriptionRenewsWithoutVat(): void {
    // Outside the EU: Commerce charges an EU seller's customer there no VAT.
    $subscription = $this->subscription('US');
    $this->assertSame('49.99', $this->amount($subscription->getTotalPrice()));

    $order = $this->renewals()->fromInvoice($subscription, $this->invoice([['Plan — yearly', 4999, 1]], 4999));

    $this->assertSame('49.99', $this->amount($order->getTotalPrice()));
    $this->assertTrue($order->isPaid());
    $this->assertSame([], $order->getItems()[0]->getAdjustments(['tax']));
  }

  /**
   * Lines taxed at different rates cannot say which rate a renewal line has.
   */
  public function testSeveralRatesAreNotGuessedBetween(): void {
    $subscription = $this->subscription('HR');
    $second = OrderItem::create(['type' => 'default', 'quantity' => 1]);
    $second->setUnitPrice(new Price('10.00', 'EUR'), TRUE);
    $second->setTitle('Printed manual', TRUE);
    $second->addAdjustment(new Adjustment([
      'type' => 'tax',
      'label' => 'VAT',
      'amount' => new Price('0.50', 'EUR'),
      'percentage' => '0.05',
      'source_id' => 'european_union_vat|hr|super_reduced',
    ]));
    $second->save();
    $subscription->addItem($second);
    $subscription->save();

    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())->method('warning');
    $order = $this->renewals($logger)->fromInvoice($subscription, $this->invoice([['Plan — yearly', 6249, 1]], 6249));

    $this->assertSame('62.49', $this->amount($order->getTotalPrice()), 'Still never re-priced.');
    $this->assertSame([], $order->getItems()[0]->getAdjustments(['tax']));
  }

  /**
   * The service under test.
   */
  private function renewals(?LoggerInterface $logger = NULL): RenewalOrders {
    return new RenewalOrders(
      $this->container->get('entity_type.manager'),
      $this->container->get('commerce_price.minor_units_converter'),
      $logger ?? new NullLogger(),
      new Conventions(),
      $this->container->get('commerce_price.rounder'),
    );
  }

  /**
   * A subscription order for a customer in a country, taxed as Commerce does.
   */
  private function subscription(string $country): OrderInterface {
    $profile = Profile::create([
      'type' => 'customer',
      'uid' => 0,
      'address' => [
        'country_code' => $country,
        'locality' => 'Town',
        'postal_code' => '10000',
        'address_line1' => 'Street 1',
        'administrative_area' => $country === 'US' ? 'NY' : '',
      ],
    ]);
    $profile->save();

    $item = OrderItem::create(['type' => 'default', 'quantity' => 1]);
    $item->setUnitPrice(new Price('49.99', 'EUR'), TRUE);
    $item->setTitle('Plan — yearly', TRUE);
    $item->save();

    $order = Order::create([
      'type' => 'default',
      'state' => 'draft',
      'store_id' => 1,
      'uid' => 1,
      'mail' => 'anna@example.test',
      'billing_profile' => $profile,
      'payment_gateway' => 'stripe_subscription',
      'order_items' => [$item],
    ]);
    $order->setData(StripeSubscription::SUBSCRIPTION_KEY, 'sub_test');
    // Taxed the way checkout taxes it: by Commerce's own order refresh.
    $order->setRefreshState(OrderInterface::REFRESH_ON_SAVE);
    $order->save();
    $order->getState()->applyTransitionById('place');
    $order->save();

    return $order;
  }

  /**
   * The subscription order's VAT line.
   */
  private function subscriptionTax(OrderInterface $order): Adjustment {
    return $order->getItems()[0]->getAdjustments(['tax'])[0];
  }

  /**
   * A paid Stripe invoice.
   *
   * @param array<int, array{string, int, int}> $lines
   *   Description, total in minor units, quantity.
   * @param int $paid
   *   What the invoice collected, in minor units.
   */
  private function invoice(array $lines, int $paid): Invoice {
    $data = [];
    foreach ($lines as [$description, $amount, $quantity]) {
      $data[] = ['description' => $description, 'amount' => $amount, 'quantity' => $quantity];
    }
    return Invoice::constructFrom([
      'id' => 'in_taxed',
      'number' => 'INV-0100',
      'currency' => 'eur',
      'amount_paid' => $paid,
      'period_start' => 1_700_000_000,
      'period_end' => 1_731_536_000,
      'status_transitions' => ['paid_at' => 1_700_000_500],
      'lines' => ['data' => $data],
      'parent' => ['subscription_details' => ['subscription' => 'sub_test']],
    ]);
  }

  /**
   * A price's amount to two places.
   */
  private function amount(?Price $price): string {
    $this->assertNotNull($price);
    return number_format((float) $price->getNumber(), 2, '.', '');
  }

}

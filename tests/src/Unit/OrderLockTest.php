<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_stripe_recurring\Unit;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_payment\Exception\PaymentGatewayException;
use Drupal\commerce_stripe_recurring\Conventions;
use Drupal\commerce_stripe_recurring\OrderLock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * The lock every write to a subscription order takes.
 */
#[CoversClass(OrderLock::class)]
#[Group('commerce_stripe_recurring')]
final class OrderLockTest extends UnitTestCase {

  /**
   * A run inside another on the same order keeps the lock until both end.
   *
   * Released by the inner run, the lock was free while the outer run was
   * still writing, and a webhook could change the order underneath it.
   */
  public function testNestedRunKeepsTheLock(): void {
    $events = [];
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturnCallback(function (string $name) use (&$events): bool {
      $events[] = 'acquire ' . $name;
      return TRUE;
    });
    $lock->method('release')->willReturnCallback(function (string $name) use (&$events): void {
      $events[] = 'release ' . $name;
    });

    $order = $this->createMock(OrderInterface::class);
    $order->method('id')->willReturn(7);
    $locks = $this->orderLock($lock, $order);

    $locks->run($order, function () use ($locks, $order, &$events): void {
      $locks->run($order, function () use (&$events): void {
        $events[] = 'inner';
      });
      $events[] = 'outer, after the inner run';
    });

    $this->assertSame([
      'acquire order:7',
      'inner',
      'outer, after the inner run',
      'release order:7',
    ], $events);
  }

  /**
   * A run that throws still releases the lock, once.
   */
  public function testFailedRunReleasesTheLock(): void {
    $released = 0;
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $lock->method('release')->willReturnCallback(function () use (&$released): void {
      $released++;
    });

    $order = $this->createMock(OrderInterface::class);
    $order->method('id')->willReturn(7);
    $locks = $this->orderLock($lock, $order);

    try {
      $locks->run($order, function () use ($locks, $order): void {
        $locks->run($order, function (): void {
          throw new \RuntimeException('The write failed.');
        });
      });
      $this->fail('The failure was swallowed.');
    }
    catch (\RuntimeException) {
      // Expected.
    }

    // Read now and asserted with the second count: once asserted to be 1,
    // $released stays 1 for PHPStan, which cannot see the lock change it.
    $releasedAfterTheFailure = $released;

    // And the next run takes it afresh.
    $locks->run($order, static fn (): bool => TRUE);
    $this->assertSame([1, 2], [$releasedAfterTheFailure, $released]);
  }

  /**
   * A lock another request lets go of during the wait is taken.
   *
   * The backend's wait() answers FALSE when the lock may be free: read the
   * other way round, a run refused exactly the lock it could now have.
   */
  public function testLockFreedDuringTheWaitIsTaken(): void {
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturnOnConsecutiveCalls(FALSE, TRUE);
    $lock->expects($this->once())->method('wait')->with('order:7', 15)->willReturn(FALSE);
    $lock->expects($this->once())->method('release')->with('order:7');

    $order = $this->createMock(OrderInterface::class);
    $order->method('id')->willReturn(7);

    $this->assertSame('written', $this->orderLock($lock, $order)->run($order, static fn (): string => 'written'));
  }

  /**
   * A lock still held after the wait is refused, and nothing runs.
   */
  public function testLockHeldThroughTheWaitIsRefused(): void {
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(FALSE);
    $lock->expects($this->once())->method('wait')->willReturn(TRUE);
    $lock->expects($this->never())->method('release');

    $order = $this->createMock(OrderInterface::class);
    $order->method('id')->willReturn(7);

    $ran = FALSE;
    try {
      $this->orderLock($lock, $order)->run($order, function () use (&$ran): void {
        $ran = TRUE;
      });
      $this->fail('A lock held elsewhere was taken.');
    }
    catch (PaymentGatewayException) {
      // Expected.
    }
    $this->assertFalse($ran);
  }

  /**
   * The service, with an order storage that returns the order.
   */
  private function orderLock(LockBackendInterface $lock, OrderInterface $order): OrderLock {
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->willReturn($order);
    $entities = $this->createMock(EntityTypeManagerInterface::class);
    $entities->method('getStorage')->willReturn($storage);

    return new OrderLock($lock, $entities, new Conventions(['lock_prefix' => 'order:']));
  }

}

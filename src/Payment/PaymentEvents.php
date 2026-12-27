<?php

declare(strict_types=1);

namespace App\Payment;

use CoreCommerce\Core\Application;
use CoreCommerce\Core\Hooks\HookService;

/**
 * What happened to the money of an order, told to whoever listens (accounting plugins). Raised inside the transaction that saved it;
 * a listener that fails is logged and the payment goes on (see OrderEvents).
 *
 *   payment.paid      (array $payment)  the gateway took the money, or an administrator marked the order as paid; once per payment. Keys: order_id, payment_id, amount ("12.50"), currency, gateway, reference.
 *                                       Raised even when the order no longer waits for it (cancelled meanwhile): check the status of the order.
 *                                       A manual mark has gateway "manual".
 *   payment.unpaid    (array $payment)  an administrator removed a manual mark made by mistake. Keys as payment.paid.
 *   payment.refunded  (array $refund)   money went back to the buyer. Keys: order_id, payment_id, amount ("12.50": this refund only), currency, source (admin | gateway)
 */
final class PaymentEvents
{
    public const PAID = 'payment.paid';
    public const UNPAID = 'payment.unpaid';
    public const REFUNDED = 'payment.refunded';

    /** @param array<string, mixed> $payment */
    public static function paid(array $payment): void
    {
        self::fire(self::PAID, $payment);
    }

    /** @param array<string, mixed> $payment */
    public static function unpaid(array $payment): void
    {
        self::fire(self::UNPAID, $payment);
    }

    /** @param array<string, mixed> $refund */
    public static function refunded(array $refund): void
    {
        self::fire(self::REFUNDED, $refund);
    }

    /** @param array<string, mixed> $data */
    private static function fire(string $name, array $data): void
    {
        try {
            Application::getInstance()->make(HookService::class)->do($name, $data);
        } catch (\Throwable $e) {
            \App\Logging\Logger::default()->error('Listener of ' . $name . ' failed', ['exception' => $e]);
        }
    }
}

<?php

namespace App\Payments;

/**
 * What a processor said about one charge, in the same shape for PayArc and Stripe.
 */
final readonly class ChargeResult
{
    public const SUCCEEDED = 'succeeded';

    public const DECLINED = 'declined';

    /**
     * No reliable answer (timeout, server error). The card may or may not have been charged.
     */
    public const UNKNOWN = 'unknown';

    /**
     * @param  array{reference: string, brand: ?string, last4: ?string, exp_month: ?string, exp_year: ?string}|null  $savedCard
     */
    public function __construct(
        public string $status,
        public ?string $chargeId = null,
        public ?string $brand = null,
        public ?string $last4 = null,
        public ?string $donorMessage = null,
        public ?string $gatewayMessage = null,
        public ?array $savedCard = null,
        public ?string $expMonth = null,
        public ?string $expYear = null,
    ) {}

    public function succeeded(): bool
    {
        return $this->status === self::SUCCEEDED;
    }

    public static function unknown(string $gatewayMessage): self
    {
        return new self(
            status: self::UNKNOWN,
            donorMessage: "We couldn't confirm whether your payment went through. Please don't try again; we'll check and get back to you.",
            gatewayMessage: $gatewayMessage,
        );
    }
}

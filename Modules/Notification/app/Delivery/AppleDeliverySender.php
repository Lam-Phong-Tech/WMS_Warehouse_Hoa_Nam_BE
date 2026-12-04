<?php

namespace Modules\Notification\Delivery;

/** Separate Apple envelope; legacy Android/Web send() remains data-only. */
interface AppleDeliverySender extends DeliverySender
{
    public function sendApple(string $token, array $data): array;
}

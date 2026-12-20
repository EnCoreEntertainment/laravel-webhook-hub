<?php

declare(strict_types=1);

use App\Models\OutboundDelivery;
use App\Services\DeliverySigner;

beforeEach(function (): void {
    $this->signer = new DeliverySigner;
});

it('produces a sha256-prefixed outbound signature that the receiver can verify', function (): void {
    $timestamp = 1_700_000_000;
    $body = '{"id":"abc","type":"order.paid"}';
    $signature = $this->signer->sign('whsec_outbound', $timestamp, $body);

    expect($signature)->toBe('sha256='.hash_hmac('sha256', $timestamp.'.'.$body, 'whsec_outbound'))
        ->and($this->signer->verify('whsec_outbound', $timestamp, $body, $signature))->toBeTrue()
        ->and($this->signer->verify('whsec_outbound', $timestamp, $body, substr($signature, 7)))->toBeTrue()
        ->and($this->signer->verify('wrong', $timestamp, $body, $signature))->toBeFalse()
        ->and($this->signer->verify('whsec_outbound', $timestamp, $body, 'sha256=deadbeef'))->toBeFalse()
        ->and($this->signer->verify('whsec_outbound', $timestamp, $body, null))->toBeFalse();
});

it('builds the documented outbound headers', function (): void {
    $delivery = new OutboundDelivery;
    $delivery->webhook_id = '00000000-0000-4000-8000-000000000001';

    $body = '{"type":"order.paid"}';
    $headers = $this->signer->headers($delivery, 'whsec_secret', $body, 1_700_000_000);

    expect($headers['X-Webhook-Id'])->toBe($delivery->webhook_id)
        ->and($headers['X-Webhook-Timestamp'])->toBe('1700000000')
        ->and($headers['X-Webhook-Signature'])->toBe(
            'sha256='.hash_hmac('sha256', '1700000000.'.$body, 'whsec_secret'),
        )
        ->and($headers['Content-Type'])->toBe('application/json')
        ->and($headers['User-Agent'])->toBe('laravel-webhook-hub/1.0');
});

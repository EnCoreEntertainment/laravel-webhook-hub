<?php

declare(strict_types=1);

it('returns a successful response on the landing page', function (): void {
    $this->get('/')->assertOk()->assertSee('Laravel Webhook Hub');
});

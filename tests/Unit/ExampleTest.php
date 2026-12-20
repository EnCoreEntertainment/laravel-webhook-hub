<?php

declare(strict_types=1);

it('boots the application in unit tests', function (): void {
    expect(app())->not->toBeNull();
});

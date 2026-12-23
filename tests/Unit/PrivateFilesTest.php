<?php

declare(strict_types=1);

use Lapis\Support\Files;

it('keeps new and replaced signing key files private and restores the original umask', function () {
    $file = sys_get_temp_dir() . '/lapis-private-' . bin2hex(random_bytes(8));
    $previous = umask(0o022);

    try {
        Files::writePrivate($file, 'first');
        expect(fileperms($file) & 0o777)->toBe(0o600);

        chmod($file, permissions: 0o644);
        Files::writePrivate($file, 'second');
        clearstatcache(true, $file);

        expect(file_get_contents($file))
            ->toBe('second')
            ->and(fileperms($file) & 0o777)
            ->toBe(0o600)
            ->and(umask())
            ->toBe(0o022);
    } finally {
        umask($previous);
        if (is_file($file)) {
            unlink($file);
        }
    }
})->skipOnWindows();

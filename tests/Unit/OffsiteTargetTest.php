<?php

declare(strict_types=1);

use Lapis\Backup\S3Target;
use Lapis\Backup\SftpTarget;
use Lapis\Backup\SigV4;
use Lapis\LapisConfig;
use Lapis\SiteCodeWasInvalid;

/*
 * The offsite targets on their own: SigV4 against AWS's documented example,
 * the URLs of AWS and custom endpoints, the bucket listing, the option checks,
 * and the batches SftpTarget hands to sftp.
 */

it('signs a request exactly as AWS documents it (GET Bucket, SigV4 example)', function () {
    // docs.aws.amazon.com/AmazonS3/latest/API/sig-v4-header-based-auth.html, "GET Bucket (List Objects)".
    $signer = new SigV4('AKIAIOSFODNN7EXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 'us-east-1');
    $emptyHash = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855'; // SHA-256 of no body

    $headers = $signer->headers('GET', 'examplebucket.s3.amazonaws.com', '/', SigV4::query(['prefix' => 'J', 'max-keys' => '2']), $emptyHash, time: 1_369_353_600); // 2013-05-24 00:00 UTC

    expect($headers)
        ->toMatchArray(['host' => 'examplebucket.s3.amazonaws.com', 'x-amz-date' => '20130524T000000Z', 'x-amz-content-sha256' => $emptyHash])
        ->and($headers['Authorization'])
        ->toBe(
            'AWS4-HMAC-SHA256 Credential=AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request,'
            . 'SignedHeaders=host;x-amz-content-sha256;x-amz-date,'
            . 'Signature=34b48302e7b5fa45bde8084f4b7868a86f0a534bc59db6670ed5711ef69dc6f7',
        );
});

it('sorts and encodes the canonical query string', function () {
    expect(SigV4::query(['prefix' => 'site/a b', 'list-type' => '2', 'delimiter' => '/']))->toBe('delimiter=%2F&list-type=2&prefix=site%2Fa%20b');
});

it('puts the bucket in the host on AWS and in the path on a custom endpoint', function () {
    $aws = new S3Target('my-backups', 'key', 'secret', region: 'eu-central-1');
    $r2 = new S3Target('my-backups', 'key', 'secret', endpoint: 'https://ACCOUNT.r2.cloudflarestorage.com', region: 'auto', prefix: 'site/daily');
    $minio = new S3Target('my-backups', 'key', 'secret', endpoint: 'http://localhost:9000/');
    $spaces = new S3Target('my-backups', 'key', 'secret', endpoint: 'https://fra1.digitaloceanspaces.com', pathStyle: false);

    expect($aws->url('a.tar.gz'))
        ->toBe(['https', 'my-backups.s3.eu-central-1.amazonaws.com', '/a.tar.gz'])
        ->and($r2->url('site/daily/a.tar.gz'))
        ->toBe(['https', 'account.r2.cloudflarestorage.com', '/my-backups/site/daily/a.tar.gz'])
        ->and($minio->url(''))
        ->toBe(['http', 'localhost:9000', '/my-backups/'])
        ->and($spaces->url('a.tar.gz'))
        ->toBe(['https', 'my-backups.fra1.digitaloceanspaces.com', '/a.tar.gz'])
        ->and($r2->name())
        ->toBe('s3://my-backups/site/daily');
});

it('reads the keys and the next page of a ListObjectsV2 answer', function () {
    $xml = <<<'XML'
    <?xml version="1.0" encoding="UTF-8"?>
    <ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">
      <Name>my-backups</Name><Prefix>site/</Prefix><KeyCount>2</KeyCount><IsTruncated>true</IsTruncated>
      <NextContinuationToken>1ueGcxLPRx1Tr/XYExHnhbYLgveDs2J/wm36Hy4vbOwM=</NextContinuationToken>
      <Contents><Key>site/lapis-20260101-000000.tar.gz</Key><Size>10</Size></Contents>
      <Contents><Key>site/manual.tar.gz</Key><Size>10</Size></Contents>
      <CommonPrefixes><Prefix>site/old/</Prefix></CommonPrefixes>
    </ListBucketResult>
    XML;

    expect(S3Target::parseList($xml))
        ->toBe(['keys' => ['site/lapis-20260101-000000.tar.gz', 'site/manual.tar.gz'], 'next' => '1ueGcxLPRx1Tr/XYExHnhbYLgveDs2J/wm36Hy4vbOwM='])
        ->and(S3Target::parseList('<ListBucketResult><IsTruncated>false</IsTruncated></ListBucketResult>'))
        ->toBe(['keys' => [], 'next' => '']);
});

it('refuses a listing that is no XML', function () {
    S3Target::parseList('<html>Bad gateway');
})->throws(RuntimeException::class, 'no XML');

it('stops the site on a half-configured target', function (Closure $make, string $message) {
    expect($make)->toThrow(SiteCodeWasInvalid::class, $message);
})->with([
    'no key' => [fn () => new S3Target('bucket', '', 'secret'), 'BACKUP_S3_KEY'],
    'no secret' => [fn () => new S3Target('bucket', 'key', ''), 'BACKUP_S3_SECRET'],
    'a bucket with a slash' => [fn () => new S3Target('bucket/../x', 'key', 'secret'), 'BACKUP_S3_BUCKET'],
    'an endpoint with a path' => [fn () => new S3Target('bucket', 'key', 'secret', endpoint: 'https://r2.example/bucket'), 'BACKUP_S3_ENDPOINT'],
    'no scheme' => [fn () => new S3Target('bucket', 'key', 'secret', endpoint: 'r2.example'), 'BACKUP_S3_ENDPOINT'],
    'a prefix with ..' => [fn () => new S3Target('bucket', 'key', 'secret', prefix: 'site/../other'), 'BACKUP_S3_PREFIX'],
    'a prefix ending in /' => [fn () => new S3Target('bucket', 'key', 'secret', prefix: 'site/'), 'BACKUP_S3_PREFIX'],
    'an SFTP host like an option' => [fn () => new SftpTarget('-oProxyCommand=sh', 'backup'), 'BACKUP_SFTP_HOST'],
    'no SFTP user' => [fn () => new SftpTarget('backups.example.com', ''), 'BACKUP_SFTP_USER'],
    'an SFTP path with a quote' => [fn () => new SftpTarget('backups.example.com', 'backup', path: 'a" b'), 'BACKUP_SFTP_PATH'],
    'an SFTP port out of range' => [fn () => new SftpTarget('backups.example.com', 'backup', port: 70_000), 'BACKUP_SFTP_PORT'],
]);

it('is off without its .env keys, and off by default', function () {
    expect(S3Target::fromEnv())->toBeNull()->and(SftpTarget::fromEnv())->toBeNull()->and(new LapisConfig()->backupOffsite)->toBeNull();
});

it('drives sftp with a batch, without a shell', function () {
    $calls = [];
    $run = function (array $command, string $input) use (&$calls): array {
        $calls[] = [$command, $input];

        return [0, "sftp> ls -1 \"backups/site\"\nbackups/site/lapis-20260101-000000.tar.gz\nbackups/site/manual.tar.gz\n"];
    };
    $target = new SftpTarget('backups.example.com', 'backup', path: 'backups/site', port: 2222, key: '/home/deploy/.ssh/id_backup', run: $run);

    $target->upload('/var/www/site/storage/backups/lapis-20260101-000000.tar.gz', 'lapis-20260101-000000.tar.gz');
    $names = $target->list();
    $target->delete('manual.tar.gz');

    expect($calls[0][0])
        ->toBe(['sftp', '-b', '-', '-P', '2222', '-o', 'BatchMode=yes', '-o', 'ConnectTimeout=10', '-i', '/home/deploy/.ssh/id_backup', 'backup@backups.example.com'])
        ->and($calls[0][1])
        ->toBe(
            "-mkdir \"backups/site\"\n"
            . "put \"/var/www/site/storage/backups/lapis-20260101-000000.tar.gz\" \"backups/site/lapis-20260101-000000.tar.gz.part\"\n"
            . "rename \"backups/site/lapis-20260101-000000.tar.gz.part\" \"backups/site/lapis-20260101-000000.tar.gz\"\n",
        )
        ->and($names)
        ->toBe(['lapis-20260101-000000.tar.gz', 'manual.tar.gz'])
        ->and($calls[2][1])
        ->toBe("rm \"backups/site/manual.tar.gz\"\n")
        ->and($target->name())
        ->toBe('sftp://backup@backups.example.com:2222/backups/site');
});

it('turns a failing sftp into an error and refuses names it would have to quote', function () {
    $target = new SftpTarget('backups.example.com', 'backup', run: fn (): array => [255, 'Host key verification failed.']);

    expect($target->list(...))
        ->toThrow(RuntimeException::class, 'sftp failed (255): Host key verification failed.')
        ->and(fn () => $target->delete('../etc/passwd'))
        ->toThrow(RuntimeException::class, 'Not a backup name')
        ->and(fn () => $target->upload('/tmp/a"b.tar.gz', 'b.tar.gz'))
        ->toThrow(RuntimeException::class, 'quotes');
});

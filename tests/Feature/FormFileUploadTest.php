<?php

declare(strict_types=1);

use Laminas\Diactoros\UploadedFile;
use Lapis\Database\Db;
use Lapis\Forms\FormRegistry;
use Lapis\Forms\FormRenderer;
use Lapis\Forms\Submissions;
use Tempest\Http\GenericRequest;
use Tempest\Http\Method;
use Tempest\Http\Status;

it('renders enctype="multipart/form-data", accept attribute and hint for File fields', function () {
    $form = $this->container->get(FormRegistry::class)->get('upload');
    $html = $this->container->get(FormRenderer::class)->render($form);

    expect($html)
        ->toContain('enctype="multipart/form-data"')
        ->toContain('hx-encoding="multipart/form-data"')
        ->toContain('type="file"')
        ->toContain('name="cv"')
        ->toContain('accept=".pdf,.png"')
        ->toContain('PDF, PNG, max 1 MB');

    // A form without File fields does not set multipart enctype.
    $contact = $this->container->get(FormRegistry::class)->get('contact');
    expect($this->container->get(FormRenderer::class)->render($contact))->not->toContain('multipart/form-data');
});

it('stores valid PDF upload privately outside public/, saves metadata and attaches to notification mail', function () {
    $mail = $this->fakeMail();
    $pdf = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    $makePsrFile = static function (string $filename, string $contents): UploadedFile {
        $tmp = tempnam(sys_get_temp_dir(), prefix: 'lapis-form-upload-');
        file_put_contents((string) $tmp, $contents);

        return new UploadedFile((string) $tmp, strlen($contents), UPLOAD_ERR_OK, $filename);
    };

    $response = $this->http->sendRequest(new GenericRequest(
        method: Method::POST,
        uri: '/_lapis/forms/upload',
        body: [...$this->formToken(), 'name' => 'Ada Lovelace', 'email' => 'ada@example.com'],
        headers: ['HX-Request' => 'true', 'Sec-Fetch-Site' => 'same-origin'],
        files: [
            'cv' => $makePsrFile('Ada Resume.pdf', $pdf),
            'portfolio' => $makePsrFile('portfolio.pdf', $pdf),
        ],
    ));

    $response->assertOk();
    expect(html_entity_decode((string) $response->body))->toContain('Thank you!');

    $stored = $this->container->get(Submissions::class)->list('upload');
    expect($stored)->toHaveCount(1);

    $cvMeta = $stored[0]['data']['cv'];
    expect($cvMeta)
        ->toBeArray()
        ->and($cvMeta['original'])
        ->toBe('Ada Resume.pdf')
        ->and($cvMeta['size'])
        ->toBe(strlen($pdf))
        ->and($cvMeta['mime'])
        ->toBe('application/pdf')
        ->and($cvMeta['stored'])
        ->toStartWith('upload/')
        ->toEndWith('.pdf');

    // Stored privately under storage/forms/, never inside public/.
    $privatePath = $this->paths->formFiles($cvMeta['stored']);
    expect($privatePath)
        ->toBeFile()
        ->not
        ->toContain('/public/')
        ->and(file_get_contents($privatePath))
        ->toBe($pdf);

    // Notification mail attaches cv (attach: true), not portfolio (attach: false).
    expect($mail->sent)
        ->toHaveCount(1)
        ->and($mail->sent[0]->attachments)
        ->toHaveCount(1)
        ->and($mail->sent[0]->attachments[0]->name)
        ->toBe('Ada Resume.pdf')
        ->and($mail->sent[0]->attachments[0]->contentType)
        ->toBe('application/pdf')
        ->and(($mail->sent[0]->attachments[0]->resolve)())
        ->toBe($pdf);
});

it('accepts valid PNG uploads as well', function () {
    $png = self::image(20, 20, 'png');
    $tmp = (string) tempnam(sys_get_temp_dir(), prefix: 'lapis-form-upload-');
    file_put_contents($tmp, $png);

    $response = $this->http->sendRequest(new GenericRequest(
        method: Method::POST,
        uri: '/_lapis/forms/upload',
        body: [...$this->formToken(), 'name' => 'Grace Hopper', 'email' => 'grace@example.com'],
        headers: ['HX-Request' => 'true', 'Sec-Fetch-Site' => 'same-origin'],
        files: ['cv' => new UploadedFile($tmp, strlen($png), UPLOAD_ERR_OK, 'badge.png')],
    ));

    $response->assertOk();
    $stored = $this->container->get(Submissions::class)->list('upload');
    expect($stored)
        ->toHaveCount(1)
        ->and($stored[0]['data']['cv']['mime'])
        ->toBe('image/png')
        ->and($this->paths->formFiles($stored[0]['data']['cv']['stored']))
        ->toBeFile();
});

it('rejects missing required file, disallowed extension, oversized file and PHP disguised as PDF/PNG', function () {
    $pdf = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    $makePsrFile = static function (string $filename, string $contents): UploadedFile {
        $tmp = (string) tempnam(sys_get_temp_dir(), prefix: 'lapis-form-upload-');
        file_put_contents($tmp, $contents);

        return new UploadedFile($tmp, strlen($contents), UPLOAD_ERR_OK, $filename);
    };

    // 1. Missing required file
    $missing = $this->http->sendRequest(new GenericRequest(
        method: Method::POST,
        uri: '/_lapis/forms/upload',
        body: [...$this->formToken(), 'name' => 'Ada', 'email' => 'ada@example.com'],
        headers: ['HX-Request' => 'true', 'Sec-Fetch-Site' => 'same-origin'],
    ))->assertOk();
    expect(html_entity_decode((string) $missing->body))->toContain('Please choose a file.');

    // 2. Disallowed extension (.txt)
    $badExt = $this->http->sendRequest(new GenericRequest(
        method: Method::POST,
        uri: '/_lapis/forms/upload',
        body: [...$this->formToken(), 'name' => 'Ada', 'email' => 'ada@example.com'],
        headers: ['HX-Request' => 'true', 'Sec-Fetch-Site' => 'same-origin'],
        files: ['cv' => $makePsrFile('notes.txt', contents: 'hello world')],
    ))->assertOk();
    expect(html_entity_decode((string) $badExt->body))->toContain('This file type is not allowed');

    // 3. Oversized file (> 1 MB limit on cv)
    $tooBig = $this->http->sendRequest(new GenericRequest(
        method: Method::POST,
        uri: '/_lapis/forms/upload',
        body: [...$this->formToken(), 'name' => 'Ada', 'email' => 'ada@example.com'],
        headers: ['HX-Request' => 'true', 'Sec-Fetch-Site' => 'same-origin'],
        files: ['cv' => $makePsrFile('huge.pdf', $pdf . str_repeat('A', (1024 * 1024) + 100))],
    ))->assertOk();
    expect(html_entity_decode((string) $tooBig->body))->toContain('This file is too large');

    // 4. PHP script disguised as PDF
    $phpAsPdf = $this->http->sendRequest(new GenericRequest(
        method: Method::POST,
        uri: '/_lapis/forms/upload',
        body: [...$this->formToken(), 'name' => 'Ada', 'email' => 'ada@example.com'],
        headers: ['HX-Request' => 'true', 'Sec-Fetch-Site' => 'same-origin'],
        files: ['cv' => $makePsrFile('shell.pdf', contents: '<?php system($_GET["c"]); ?>')],
    ))->assertOk();
    expect(html_entity_decode((string) $phpAsPdf->body))->toContain('This file type is not allowed');

    // 5. PHP script disguised as PNG
    $phpAsPng = $this->http->sendRequest(new GenericRequest(
        method: Method::POST,
        uri: '/_lapis/forms/upload',
        body: [...$this->formToken(), 'name' => 'Ada', 'email' => 'ada@example.com'],
        headers: ['HX-Request' => 'true', 'Sec-Fetch-Site' => 'same-origin'],
        files: ['cv' => $makePsrFile('shell.png', contents: '<?php echo "pwned"; ?>')],
    ))->assertOk();
    expect(html_entity_decode((string) $phpAsPng->body))->toContain('This file type is not allowed');

    // None of these created a submission.
    expect($this->container->get(Submissions::class)->list('upload'))->toBeEmpty();
});

it('lets authenticated editors download private files with attachment + nosniff and denies guests with 401', function () {
    $pdf = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
    $tmp = (string) tempnam(sys_get_temp_dir(), prefix: 'lapis-form-upload-');
    file_put_contents($tmp, $pdf);

    $this->http->sendRequest(new GenericRequest(
        method: Method::POST,
        uri: '/_lapis/forms/upload',
        body: [...$this->formToken(), 'name' => 'Ada', 'email' => 'ada@example.com'],
        headers: ['HX-Request' => 'true', 'Sec-Fetch-Site' => 'same-origin'],
        files: ['cv' => new UploadedFile($tmp, strlen($pdf), UPLOAD_ERR_OK, 'resume.pdf')],
    ))->assertOk();

    $id = $this->container->get(Submissions::class)->list('upload')[0]['id'];
    $url = "/_lapis/api/forms/upload/submissions/{$id}/file/cv";

    // Guest gets 401 Unauthorized.
    $this->http->get($url)->assertStatus(Status::UNAUTHORIZED);

    // Authenticated editor downloads the file cleanly.
    $this->actingAsEditor();
    $download = $this->http->get($url)->assertOk();

    expect((string) $download->body)->toBe($pdf);
    $this
        ->assertHeaderContains($download, 'Content-Type', 'application/pdf')
        ->assertHeaderContains($download, 'Content-Disposition', 'attachment; filename="resume.pdf"')
        ->assertHeaderContains($download, 'X-Content-Type-Options', 'nosniff')
        ->assertHeaderContains($download, 'Cache-Control', 'private, no-store');

    // Missing field returns 404.
    $this->http->get("/_lapis/api/forms/upload/submissions/{$id}/file/portfolio")->assertStatus(Status::NOT_FOUND);
});

it('deletes stored private files when a submission is deleted or pruned', function () {
    $pdf = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    $makePsrFile = static function (string $filename, string $contents): UploadedFile {
        $tmp = (string) tempnam(sys_get_temp_dir(), prefix: 'lapis-form-upload-');
        file_put_contents($tmp, $contents);

        return new UploadedFile($tmp, strlen($contents), UPLOAD_ERR_OK, $filename);
    };

    // Submission 1: deleted manually via Submissions::delete()
    $this->http->sendRequest(new GenericRequest(
        method: Method::POST,
        uri: '/_lapis/forms/upload',
        body: [...$this->formToken(), 'name' => 'First', 'email' => 'first@example.com'],
        headers: ['HX-Request' => 'true', 'Sec-Fetch-Site' => 'same-origin'],
        files: ['cv' => $makePsrFile('first.pdf', $pdf)],
    ))->assertOk();

    // Submission 2: pruned via Submissions::prune()
    $this->http->sendRequest(new GenericRequest(
        method: Method::POST,
        uri: '/_lapis/forms/upload',
        body: [...$this->formToken(), 'name' => 'Second', 'email' => 'second@example.com'],
        headers: ['HX-Request' => 'true', 'Sec-Fetch-Site' => 'same-origin'],
        files: ['cv' => $makePsrFile('second.pdf', $pdf)],
    ))->assertOk();

    $submissions = $this->container->get(Submissions::class);
    $list = $submissions->list('upload');
    expect($list)->toHaveCount(2);

    $secondPath = $this->paths->formFiles($list[0]['data']['cv']['stored']);
    $firstPath = $this->paths->formFiles($list[1]['data']['cv']['stored']);
    expect($firstPath)->toBeFile()->and($secondPath)->toBeFile();

    // Delete first submission -> its file disappears, second stays.
    $submissions->delete($list[1]['id']);
    expect($firstPath)->not->toBeFile()->and($secondPath)->toBeFile();

    // Age second submission and prune -> its file disappears too.
    $this->container->get(Db::class)->run("UPDATE form_submissions SET created_at = '2000-01-01 00:00:00' WHERE id = ?", [$list[0]['id']]);
    expect($submissions->prune('upload', 30))->toBe(1);
    expect($secondPath)->not->toBeFile();
});

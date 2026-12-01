<?php

declare(strict_types=1);


use Tempest\Http\Responses\Ok;

return fn ($cms) => new Ok('<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>' . htmlspecialchars((string) $cms->setting('site_name')) . '</title></channel></rss>')
    ->addHeader('Content-Type', 'application/rss+xml; charset=utf-8');

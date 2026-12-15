<?php

declare(strict_types=1);

return fn ($cms) => $cms->feed()->fromPages($cms->pages(under: 'blog', limit: 20))->rssResponse();

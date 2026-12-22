<?php

declare(strict_types=1);

namespace Lapis\Http;

use Lapis\Webhooks\Outbox;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Responses\Json;
use Tempest\Http\Status;
use Tempest\Router\Get;
use Tempest\Router\Post;

use function ctype_digit;
use function in_array;
use function Tempest\Intl\translate;

/** Editor API of the webhook delivery log (admins only, like the audit log); never shows the signing secrets. */
final readonly class WebhooksApiController
{
    /** The editor API's checks and the outbox. */
    public function __construct(
        private EditorApi $api,
        private Outbox $outbox,
    ) {}

    /** Recent deliveries, newest first; ?status=pending|delivered|failed. */
    #[Get('/_lapis/api/webhooks')]
    public function list(Request $request): Response
    {
        $denied = $this->api->deny($request, ability: 'log');

        if (null !== $denied) {
            return $denied;
        }

        $status = EditorApi::string($request, 'status');

        return new Json(['deliveries' => $this->outbox->log(in_array($status, ['pending', 'delivered', 'failed'], strict: true) ? $status : null)]);
    }

    /** Sends a failed delivery again, now; the delivery as it ended. */
    #[Post('/_lapis/api/webhooks/{id}/retry')]
    public function retry(Request $request, string $id): Response
    {
        $denied = $this->api->deny($request, write: true, ability: 'log');

        if (null !== $denied) {
            return $denied;
        }

        $queued = ctype_digit($id) && 1 === $this->outbox->retry((int) $id);

        if (! $queued) {
            return EditorApi::error(translate('lapis.http.no_such_failed_delivery'), Status::NOT_FOUND);
        }

        $this->outbox->attempt((int) $id);

        return new Json(['ok' => true, 'delivery' => $this->outbox->find((int) $id)]);
    }
}

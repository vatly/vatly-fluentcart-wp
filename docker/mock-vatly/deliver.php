<?php
/**
 * Delivers the mock's deferred webhooks from a detached process, after the API
 * response that queued them has been sent. See MockVatly::flushDeferredWebhooks().
 */

declare(strict_types=1);

require __DIR__ . '/server.php';

(new MockVatly())->deliverQueued($argv[1] ?? '');

<?php

namespace Modules\Notification\Console\Commands;

use Illuminate\Console\Command;
use Modules\Notification\Delivery\ReadbackNotificationTest;

/** Default is a SELECT-only preview. No provider call or registry mutation. */
final class PreviewReadbackNotification extends Command
{
    protected $signature = 'notification-delivery:dev-readback {--actor-id=} {--warehouse-id=} {--document-id=} {--execute} {--confirm=} {--registration-id=} {--binding-version=} {--request-key=} {--canary-run-id=}';

    protected $description = 'Preview one owner-scoped DEV readback; execution requires an active one-message native canary and explicit confirmation.';

    public function handle(ReadbackNotificationTest $test): int
    {
        $actor = (string) $this->option('actor-id');
        $warehouse = (string) $this->option('warehouse-id');
        $document = (string) $this->option('document-id');
        $result = $test->preview($actor, $warehouse, $document);
        if ($this->option('execute')) {
            if ($this->option('confirm') !== 'SEND_ONE_DEV_READBACK') {
                $this->error('Explicit SEND_ONE_DEV_READBACK confirmation required. No notification created.');

                return self::FAILURE;
            }
            $result = $test->create($actor, $warehouse, $document, (string) $this->option('registration-id'), (int) $this->option('binding-version'), (string) $this->option('request-key'), (string) $this->option('canary-run-id'));
        }
        $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}

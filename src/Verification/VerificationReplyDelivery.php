<?php

declare(strict_types=1);

namespace App\Verification;

use App\Max\MaxBotClient;
use Doctrine\DBAL\Connection;

final class VerificationReplyDelivery
{
    public function __construct(
        private readonly Connection $db,
        private readonly MaxBotClient $bot,
    ) {
    }

    public function sendOnce(string $receiptId, int $maxUserId, VerificationReply $reply): void
    {
        if ($reply->text() === null) {
            return;
        }

        $this->db->transactional(function (Connection $db) use ($receiptId, $maxUserId, $reply): void {
            $db->executeStatement(
                'INSERT INTO verification_message_receipt (id, reply, received_at)
                 VALUES (?, ?, CURRENT_TIMESTAMP) ON CONFLICT (id) DO NOTHING',
                [$receiptId, $reply->value],
            );
            $recorded = VerificationReply::from($db->fetchOne(
                'SELECT reply FROM verification_message_receipt WHERE id = ? FOR UPDATE',
                [$receiptId],
            ));
            $text = $recorded->text();
            if ($text === null) {
                return;
            }

            $this->bot->send($maxUserId, $text, $recorded === VerificationReply::Confirmed || $recorded === VerificationReply::Launch);
            $db->update('verification_message_receipt', ['reply' => VerificationReply::ReplyDelivered->value], ['id' => $receiptId]);
        });
    }
}

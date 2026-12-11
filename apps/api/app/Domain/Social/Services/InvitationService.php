<?php

declare(strict_types=1);

namespace App\Domain\Social\Services;

use App\Domain\Social\Enums\InvitationKind;
use App\Domain\Social\Enums\InvitationStatus;
use App\Domain\Social\Models\Invitation;
use DomainException;
use Illuminate\Support\Carbon;

final class InvitationService
{
    public function __construct(private readonly BlockService $blocks)
    {
    }

    public function send(
        InvitationKind $kind,
        string $senderId,
        string $recipientId,
        ?string $roomId = null,
        int $ttlSeconds = 86_400,
    ): Invitation {
        if ($senderId === $recipientId) {
            throw new DomainException('cannot_invite_self');
        }
        if ($this->blocks->existsBetween($senderId, $recipientId)) {
            throw new DomainException('blocked');
        }
        if ($kind === InvitationKind::Room && $roomId === null) {
            throw new DomainException('room_required');
        }
        if ($kind === InvitationKind::Friendship && $roomId !== null) {
            throw new DomainException('room_not_allowed_for_friendship');
        }

        return Invitation::create([
            'kind' => $kind,
            'sender_id' => $senderId,
            'recipient_id' => $recipientId,
            'room_id' => $roomId,
            'status' => InvitationStatus::Pending,
            'expires_at' => Carbon::now()->addSeconds($ttlSeconds),
        ]);
    }

    public function accept(Invitation $invitation, string $actorId): Invitation
    {
        $this->assertActorIsRecipient($invitation, $actorId);
        $this->assertStillPending($invitation);

        $invitation->status = InvitationStatus::Accepted;
        $invitation->save();

        return $invitation;
    }

    public function decline(Invitation $invitation, string $actorId): Invitation
    {
        $this->assertActorIsRecipient($invitation, $actorId);
        $this->assertStillPending($invitation);

        $invitation->status = InvitationStatus::Declined;
        $invitation->save();

        return $invitation;
    }

    public function revoke(Invitation $invitation, string $actorId): Invitation
    {
        if ($actorId !== $invitation->sender_id) {
            throw new DomainException('only_sender_can_revoke');
        }
        $this->assertStillPending($invitation);

        $invitation->status = InvitationStatus::Revoked;
        $invitation->save();

        return $invitation;
    }

    private function assertActorIsRecipient(Invitation $invitation, string $actorId): void
    {
        if ($actorId !== $invitation->recipient_id) {
            throw new DomainException('not_recipient');
        }
    }

    private function assertStillPending(Invitation $invitation): void
    {
        if ($invitation->status !== InvitationStatus::Pending) {
            throw new DomainException('not_pending');
        }
        if ($invitation->isExpired()) {
            $invitation->status = InvitationStatus::Expired;
            $invitation->save();
            throw new DomainException('expired');
        }
    }
}

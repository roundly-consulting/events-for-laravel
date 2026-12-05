<?php

declare(strict_types=1);

namespace RoundlyConsulting\Events\Actions\Rsvps;

use Illuminate\Database\Eloquent\Model;
use RoundlyConsulting\Events\Actions\Internal\ApplySeatChangesAction;
use RoundlyConsulting\Events\Actions\Internal\AutoPromoteAction;
use RoundlyConsulting\Events\Actions\Internal\ExpireHoldsAction;
use RoundlyConsulting\Events\Enums\EventPhase;
use RoundlyConsulting\Events\Enums\RsvpStatus;
use RoundlyConsulting\Events\Exceptions\InvalidRsvpTransitionException;
use RoundlyConsulting\Events\Exceptions\RsvpClosedException;
use RoundlyConsulting\Events\Exceptions\RsvpHoldExpiredException;
use RoundlyConsulting\Events\Exceptions\RsvpNotFoundException;
use RoundlyConsulting\Events\Models\Event;
use RoundlyConsulting\Events\Models\Rsvp;
use RoundlyConsulting\Events\Support\EventTransaction;
use RoundlyConsulting\Events\Support\RsvpRules;
use RoundlyConsulting\Events\Support\SeatBook;
use RoundlyConsulting\Events\Support\SeatErrors;

/**
 * A manager confirms a held RSVP by hand — paid at the door, say: held → going. With a payment
 * reference the seat counts as paid (the reference is stored, the amount kept). Without one it
 * was paid another way: the hold's online checkout, its URL and amount are dropped, so a later
 * online payment of it is not found (refund) and leaving reports no payment. A lapsed hold takes
 * a free seat again, or the event is full. Not bound to the start (cash at the door comes after
 * it); a cancelled event refuses (`RsvpClosedException`).
 */
final readonly class ConfirmRsvpAction
{
    public function __construct(
        private ApplySeatChangesAction $seats,
        private ExpireHoldsAction $holds,
        private AutoPromoteAction $promote,
    ) {}

    public function execute(Event $event, Rsvp|Model $who, ?string $reference = null, ?Model $actor = null): Rsvp
    {
        return EventTransaction::run($event, function () use ($event, $who, $reference, $actor): Rsvp {
            $book = SeatBook::open($event);

            if ($event->phase === EventPhase::Cancelled) {
                throw RsvpClosedException::closed();
            }

            $expired = $this->holds->execute($book);
            $rsvp = RsvpRules::rsvpOf($event, $who) ?? throw RsvpNotFoundException::missing();
            $tierId = $rsvp->tier_id === null ? null : (int) $rsvp->tier_id;

            if ($rsvp->status === RsvpStatus::Going) {
                if ($expired > 0) {
                    $this->promote->execute($book);
                }

                return $rsvp;
            }

            // A lapsed hold whose ticket type was deleted since can't come back: refund it.
            if ($rsvp->status === RsvpStatus::Expired && $tierId !== null && $book->tier($tierId) === null) {
                throw RsvpHoldExpiredException::expired();
            }

            if ($rsvp->status === RsvpStatus::Expired && ! $book->fits($rsvp->partySize(), $tierId)) {
                throw SeatErrors::noRoom($book, $rsvp->partySize());
            }

            if ($rsvp->status !== RsvpStatus::Held && $rsvp->status !== RsvpStatus::Expired) {
                throw InvalidRsvpTransitionException::notHeld();
            }

            if ($reference !== null) {
                $rsvp->payment_reference = $reference;
            }

            $this->seats->execute($book, $rsvp, RsvpStatus::Going, $rsvp->guests, $tierId, $actor, late: $rsvp->status === RsvpStatus::Expired, paid: $reference !== null);
            // Lapsed holds released above give their seats to the waitlist.
            $this->promote->execute($book);

            return $rsvp;
        });
    }
}

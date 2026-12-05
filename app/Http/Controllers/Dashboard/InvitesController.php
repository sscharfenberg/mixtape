<?php

declare(strict_types=1);

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Http\Requests\Invites\ShowInvitesRequest;
use App\Models\Invite;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The invites this account minted, at `/dashboard/invites` — where an admin mints a new one and
 * withdraws the ones still outstanding.
 *
 * A DASHBOARD SUBPAGE, reached from a section on the dashboard, for the reason the share links are
 * one: a list of unknown length has no business in the middle of a settings page. Only the
 * reader's OWN invites — an instance with two admins shows each their own, and one minted at the
 * shell (no owner) appears on nobody's.
 *
 * TWO LISTS, like the share links: the invites that would still register somebody, soonest to
 * expire first, and the ones that ran out, most recently dead first. A redeemed invite is in
 * neither — redemption deletes the row (CreateNewUser), so what is listed is only ever what is
 * still outstanding or has lapsed.
 *
 * NO LINK IS SENT, because none exists: only the hash of an invite's code is stored, and the link
 * that carries the plaintext is shown once, at minting (InviteController::store). The page says
 * so rather than offering a copy button it could not fill.
 */
class InvitesController extends Controller
{
    /** Render the reader's invites, split by whether they still work. */
    public function __invoke(ShowInvitesRequest $request): Response
    {
        [$live, $dead] = Invite::query()
            ->where('user_id', $request->user()->id)
            ->orderBy('valid_until')
            ->get(['id', 'note', 'valid_until', 'created_at'])
            ->partition(fn (Invite $invite): bool => $invite->isLive());

        return Inertia::render('Dashboard/Invites/InvitesPage', [
            'invites' => $this->rows($live),
            // Reversed for the same reason as the expired share links: the one that died most
            // recently is the one a reader is asking after.
            'expiredInvites' => $this->rows($dead->reverse()),
            // False for an account that lost the admin role but still owns invites: it may tidy
            // them up here, and may not mint more (ShowInvitesRequest says why it gets in at all).
            'canMint' => $request->user()->canInvite(),
            'lifetimeDays' => Invite::LIFETIME_DAYS,
            'maxDays' => Invite::MAX_DAYS,
        ]);
    }

    /**
     * The row shape the page draws: raw instants for the client to format in the reader's locale.
     *
     * @param  Collection<int, Invite>  $invites
     * @return list<array{id: string, note: string|null, createdAt: string, validUntil: string}>
     */
    private function rows(Collection $invites): array
    {
        return $invites
            ->map(fn (Invite $invite): array => [
                'id' => $invite->id,
                'note' => $invite->note,
                'createdAt' => $invite->created_at->toIso8601String(),
                'validUntil' => $invite->valid_until->toIso8601String(),
            ])
            ->values()
            ->all();
    }
}

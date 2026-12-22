<?php

namespace App\Http\Controllers\Console;

use App\Http\Controllers\Controller;
use App\Models\GroupInvitation;
use App\Services\MembersService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The invited person's side of a team invitation. Anyone else gets a 404. */
class InvitationController extends Controller
{
    public function __construct(private readonly MembersService $members) {}

    public function show(Request $request, GroupInvitation $invitation): Response
    {
        $this->assertOpenFor($request, $invitation);

        return Inertia::render('Console/Invitation', [
            'invitation' => ['id' => $invitation->id, 'manager_email' => $invitation->group->owner?->email],
        ]);
    }

    public function accept(Request $request, GroupInvitation $invitation): RedirectResponse
    {
        $this->assertOpenFor($request, $invitation);

        $this->members->accept($invitation, $request->user());

        return redirect()->route('console.dashboard')->with('success', 'You joined the team.');
    }

    private function assertOpenFor(Request $request, GroupInvitation $invitation): void
    {
        abort_unless($invitation->user_id === $request->user()->id && $invitation->isActive(), 404);
    }
}

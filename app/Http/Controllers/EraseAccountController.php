<?php

namespace App\Http\Controllers;

use App\Actions\Privacy\ErasePerson;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * EA-3 (D-04): self-service erasure for people who sign in through InfoDot only (they have no local password, so
 * Jetstream's delete form, which asks for one, is off under InfoDot sign-in). Typing their own email address is the
 * confirmation; the request is throttled and audited (ErasePerson).
 */
class EraseAccountController extends Controller
{
    public function __invoke(Request $request, ErasePerson $erase): RedirectResponse
    {
        $user = $request->user();

        $request->validateWithBag('eraseAccount', ['confirm_email' => ['required', 'string', 'max:255']]);

        if (mb_strtolower(trim((string) $request->input('confirm_email'))) !== mb_strtolower((string) $user->email)) {
            throw ValidationException::withMessages(['confirm_email' => 'Type your own email address exactly to confirm.'])->errorBag('eraseAccount');
        }

        try {
            $erase($user);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['confirm_email' => collect($e->errors())->flatten()->all()])->errorBag('eraseAccount');
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/')->with('status', 'Your Dot.HR account is erased. Your InfoDot account is separate: manage it in InfoDot.');
    }
}

<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Mail\KassierNotice;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Audit;
use App\Services\Ledger;
use App\Services\LedgerException;
use App\Services\MailSettings;
use App\Support\AppSettings;
use App\Support\Money;
use App\Support\UserRules;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

/**
 * User management for kassiers and admins. Only admins change roles or touch admin accounts.
 */
class UserController extends Controller
{
    /** Page shell of the Livewire component App\Livewire\Backend\Users (tabs "Benutzer" and "Einladungen"). */
    public function index(): View
    {
        return view('backend.users.index');
    }

    /** Host page of the Livewire component App\Livewire\Backend\UserShow (1.36.0); the forms post here. */
    public function show(User $user): View
    {
        return view('backend.users.show', ['user' => $user]);
    }

    public function limit(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate(['overdraft_limit' => ['nullable', 'string', 'max:20']]);
        $value = trim((string) ($data['overdraft_limit'] ?? ''));
        $limit = null;
        if ($value !== '') {
            $limit = Money::parse($value);
            if ($limit === null || $limit < 0) {
                throw ValidationException::withMessages(['overdraft_limit' => __('ledger.amount_invalid')]);
            }
        }

        Audit::save('user.limit', $user->forceFill(['overdraft_limit' => $limit]));

        return back()->with('status', __('users.limit_saved'));
    }

    /**
     * Internal note (kassier and admin, also on admin accounts); never shown in the user frontend.
     */
    public function note(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate(['staff_note' => ['nullable', 'string', 'max:100']]);
        $note = trim((string) ($data['staff_note'] ?? ''));
        $note = $note === '' ? null : $note;
        $old = $user->staff_note;

        // Logged by hand: the encrypted cast would put ciphertext into the audit log.
        if ($note !== $old) {
            DB::transaction(function () use ($user, $note, $old) {
                $user->forceFill(['staff_note' => $note])->save();
                Audit::log('user.note', $user, ['staff_note' => $old], ['staff_note' => $note]);
            });
        }

        return back()->with('status', __('users.note_saved'));
    }

    public function password(Request $request, User $user): RedirectResponse
    {
        $this->guardAdminTarget($request, $user);
        $data = $request->validate(['password' => UserRules::password()]);

        Audit::save('user.password_reset', $user->forceFill([
            'password' => $data['password'],
            'must_change_password' => $request->boolean('must_change'),
            'remember_token' => null,
        ]), true);

        return back()->with('status', __('users.password_set'));
    }

    /**
     * Changes the login name (kassier and admin; kassiers not on admin accounts, one's own account is allowed).
     * The account's email gets a notice with the old and new name; a failed mail keeps the change.
     */
    public function username(Request $request, User $user): RedirectResponse
    {
        $this->guardAdminTarget($request, $user);
        $request->merge(['username' => Str::lower(trim((string) $request->input('username')))]);
        $data = $request->validate(['username' => UserRules::username($user->id)]);

        $old = (string) $user->username;
        $new = $data['username'];
        if ($old === $new) {
            return back()->with('status', __('users.username_unchanged'));
        }

        Audit::save('user.username_changed', $user->forceFill(['username' => $new]));

        $email = trim((string) $user->email);
        if ($email === '') {
            return back()->with('status', __('users.username_saved_no_mail'));
        }

        $lines = [__('mail.username_line', ['name' => $user->displayName()]), __('mail.username_line_login')];
        $outro = [];
        if ($this->personalLoginApplies($user)) {
            $outro[] = __('mail.username_personal', ['url' => route('login.personal.user', $new)]);
        }

        try {
            MailSettings::apply();
            Mail::to($email)->send(new KassierNotice(
                __('mail.username_subject'),
                $lines,
                route('login'),
                __('mail.username_button'),
                [
                    __('mail.username_row_old') => $old,
                    __('mail.username_row_new') => $new,
                    __('mail.username_row_by') => $request->user()->displayName(),
                    __('mail.username_row_time') => local_time(now()),
                ],
                null,
                $outro,
            ));
        } catch (Throwable $e) {
            Log::warning('Login name notice failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);

            return back()->with('warning', __('users.username_saved_mail_failed'));
        }

        return back()->with('status', __('users.username_saved'));
    }

    /** The personal login link only works with the feature on and a complete, linked personal provider. */
    private function personalLoginApplies(User $user): bool
    {
        if (! AppSettings::personalSsoAllowed()) {
            return false;
        }
        $provider = $user->personalSsoProvider()->first();

        return $provider !== null && $provider->isUsable()
            && $provider->identities()->where('user_id', $user->id)->exists();
    }

    public function resetTotp(Request $request, User $user): RedirectResponse
    {
        $this->guardAdminTarget($request, $user);
        DB::transaction(function () use ($user) {
            $user->disableTotp();
            Audit::log('user.totp_reset', $user);
        });

        return back()->with('status', __('users.totp_reset_done'));
    }

    public function status(Request $request, User $user): RedirectResponse
    {
        $this->guardAdminTarget($request, $user);
        abort_if($user->id === $request->user()->id, 403);
        $active = $request->boolean('active');

        $error = DB::transaction(function () use ($user, $active) {
            // Active admins first (by id), then the target: two admins deactivating each other serialise here.
            $activeAdmins = self::lockActiveAdmins();
            $fresh = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            // A locked account is unlocked (or deactivated after unlocking) via its own actions.
            if ($fresh->isLocked()) {
                return __('users.status_locked');
            }
            if (! $active) {
                // Money first: an account with a balance or open items leaves via the leave flow
                // or after a correction, never silently.
                $pending = Transaction::query()->where('user_id', $fresh->id)->pending()->exists();
                if ($fresh->balance() !== 0 || $pending) {
                    return __('users.deactivate_blocked');
                }
                if ($fresh->isAdmin() && $fresh->isActive() && $activeAdmins <= 1) {
                    return __('users.last_admin_active');
                }
            }

            Audit::save('user.status', $fresh->forceFill([
                'status' => $active ? User::STATUS_ACTIVE : User::STATUS_LEFT,
                'left_at' => $active ? null : now(),
            ]));

            return null;
        });

        if ($error !== null) {
            return back()->with('error', $error);
        }

        return back()->with('status', $active ? __('users.reactivated') : __('users.deactivated'));
    }

    /**
     * Locks an account (kassier/admin, reason required). Unlike deactivating it works with debts or pending
     * items: balance and bookings stay, the user can no longer sign in. Kassiers cannot lock admins, nobody
     * locks himself, the last active admin cannot be locked.
     */
    public function lock(Request $request, User $user): RedirectResponse
    {
        $this->guardAdminTarget($request, $user);
        abort_if($user->id === $request->user()->id, 403);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']], ['reason.required' => __('users.lock_reason_required')]);

        $error = DB::transaction(function () use ($user, $data, $request) {
            // Active admins first (by id), then the target: two admins locking each other serialise here.
            $activeAdmins = self::lockActiveAdmins();
            $fresh = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if (! $fresh->isActive()) {
                return __('users.lock_not_active');
            }
            if ($fresh->isAdmin() && $activeAdmins <= 1) {
                return __('users.last_admin_lock');
            }
            Audit::save('user.lock', $fresh->forceFill([
                'status' => User::STATUS_LOCKED,
                'locked_at' => now(),
                'locked_reason' => trim($data['reason']),
                'locked_by' => $request->user()->id,
            ]));

            return null;
        });

        return $error !== null ? back()->with('error', $error) : back()->with('status', __('users.locked_done'));
    }

    /** Unlock: the account is active again (reason and lock data are cleared, the audit log keeps them). */
    public function unlock(Request $request, User $user): RedirectResponse
    {
        $this->guardAdminTarget($request, $user);

        $unlocked = DB::transaction(function () use ($user) {
            // Re-read under lock: a parallel unlock or leave must not be overwritten.
            $fresh = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if (! $fresh->isLocked()) {
                return false;
            }
            Audit::save('user.unlock', $fresh->forceFill([
                'status' => User::STATUS_ACTIVE,
                'locked_at' => null,
                'locked_reason' => null,
                'locked_by' => null,
            ]));

            return true;
        });

        return $unlocked ? back()->with('status', __('users.unlocked_done')) : back()->with('error', __('users.unlock_not_locked'));
    }

    /** Storno of a beer, round or given gift of this user (any time after the undo window, note required). */
    public function storno(Request $request, User $user, Transaction $transaction): RedirectResponse
    {
        abort_unless($transaction->user_id === $user->id, 404);
        $data = $request->validate(['note' => ['required', 'string', 'max:500']], ['note.required' => __('ledger.storno_note_required')]);

        try {
            Ledger::storno($transaction, $request->user(), $data['note']);
        } catch (LedgerException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', __('ledger.storno_done'));
    }

    public function deposit(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'string', 'max:20'],
            'method' => ['required', Rule::in(Transaction::METHODS)],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $amount = Money::parse($data['amount']);
        if ($amount === null || $amount <= 0) {
            throw ValidationException::withMessages(['amount' => __('ledger.amount_invalid')]);
        }

        try {
            Ledger::bookDeposit($user, $amount, $data['method'], $request->user(), $data['note'] ?? null);
        } catch (LedgerException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', __('ledger.deposit_booked'));
    }

    public function correction(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'string', 'max:20'],
            'note' => ['required', 'string', 'max:500'],
        ]);
        $amount = Money::parse($data['amount']);
        if ($amount === null || $amount === 0) {
            throw ValidationException::withMessages(['amount' => __('ledger.amount_invalid')]);
        }

        try {
            Ledger::correction($user, $amount, $data['note'], $request->user());
        } catch (LedgerException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', __('ledger.correction_booked'));
    }

    public function role(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate(['role' => ['required', Rule::in(User::ROLES)]]);

        // The last admin cannot lose the role.
        if ($user->isAdmin() && $data['role'] !== User::ROLE_ADMIN
            && User::query()->where('role', User::ROLE_ADMIN)->where('status', User::STATUS_ACTIVE)->count() <= 1) {
            return back()->with('error', __('users.last_admin'));
        }

        // Kassiers and admins need an e-mail address (notifications, password reset).
        if ($data['role'] !== User::ROLE_USER && (string) $user->email === '') {
            return back()->with('error', __('users.role_email_required'));
        }

        // "Nur Verwaltung" exists only for kassiers and admins.
        Audit::save('user.role', $user->forceFill(['role' => $data['role']] + ($data['role'] === User::ROLE_USER ? ['admin_only' => false] : [])));

        return back()->with('status', __('users.role_saved'));
    }

    /** "Nur Verwaltung" on/off (admins only; also for the own account). */
    public function adminOnly(Request $request, User $user): RedirectResponse
    {
        $on = $request->boolean('admin_only');

        try {
            Ledger::setAdminOnly($user, $on);
        } catch (LedgerException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', __($on ? 'account.admin_only_on' : 'account.admin_only_off'));
    }

    /**
     * Locks the rows of all active admins (ordered by id, inside a DB transaction) and returns their number,
     * so the "last active admin" rule holds against parallel lock/deactivate requests.
     */
    private static function lockActiveAdmins(): int
    {
        return User::query()->where('role', User::ROLE_ADMIN)->where('status', User::STATUS_ACTIVE)
            ->orderBy('id')->lockForUpdate()->get(['id'])->count();
    }

    /** Kassiers must not take over admin accounts (password, TOTP, status). */
    private function guardAdminTarget(Request $request, User $user): void
    {
        abort_if($user->isAdmin() && ! $request->user()->isAdmin(), 403);
    }
}

<?php

namespace App\Http\Controllers;

use App\Auth\Permission;
use App\Auth\Role;
use App\Auth\Roles;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class UserController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'users' => ['required', 'array'],
            'users.*.uuid' => ['required', 'string', 'max:40'],
            'users.*.name' => ['required', 'string', 'max:255'],
            'users.*.email' => ['nullable', 'email', 'max:255'],
            'users.*.roles' => ['nullable', 'array'],
            'users.*.roles.*' => ['string', Rule::in(Role::ALL)],
        ], [
            'users.*.email.email' => 'One of the emails is not an email address.',
            'users.*.roles.*.in' => 'Choose roles from the list.',
        ]);

        $assignRoles = $request->user()->can(Permission::ROLES_ASSIGN);

        try {
            DB::transaction(function () use ($data, $assignRoles) {
                // Members losing the configuration manager role go last, so the role can move to someone else in one save.
                $rows = collect($data['users'])->filter(fn(array $row) => !empty($row['email']))
                    ->sortBy(fn(array $row) => in_array(Role::CONFIGURATION_MANAGER, $row['roles'] ?? [], true) ? 0 : 1)
                    ->values();
                foreach ($rows as $row) {
                    $uuid = str_replace(['{', '}'], '', $row['uuid']);
                    $user = User::find($uuid);
                    if ($user === null) {
                        $user = new User();
                        $user->uuid = $uuid;
                        $user->name = $row['name'];
                    }
                    $user->email = $row['email'];
                    $user->save();
                    if ($assignRoles) {
                        Roles::assign($user, $row['roles'] ?? []);
                    }
                }
            });
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['users' => $e->getMessage()])->redirectTo(url('configuration') . '#users');
        }

        return redirect()->to(url('configuration') . '#users')->with('status', $assignRoles ? 'Logins and roles saved.' : 'Logins saved.');
    }
}

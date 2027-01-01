<?php

namespace App\Actions\Fortify;

use App\Actions\CreateWorkspaceForUser;
use App\Models\User;
use App\Models\WorkspaceInvitation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\CreatesNewUsers;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules;

    public function __construct(private readonly CreateWorkspaceForUser $createWorkspaceForUser) {}

    /**
     * Validate and create a newly registered user.
     *
     * @param  array<string, string>  $input
     *
     * @throws ValidationException
     */
    public function create(array $input): User
    {
        $input['email'] = Str::lower(trim($input['email']));
        $invited = isset($input['invitation']);

        Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'workspace_name' => $invited ? ['missing'] : ['required', 'string', 'min:2', 'max:120'],
            'invitation' => ['sometimes', 'required', 'string', 'ulid'],
            'profile_reminder' => $invited ? ['missing'] : ['sometimes', 'boolean'],
            'email' => [
                'required',
                'string',
                'email',
                'max:255',
                Rule::unique(User::class),
            ],
            'password' => $this->passwordRules(),
        ])->validate();

        return DB::transaction(function () use ($input, $invited): User {
            if ($invited && (WorkspaceInvitation::intended() !== $input['invitation']
                || ! WorkspaceInvitation::query()->where('public_id', $input['invitation'])->lockForUpdate()
                    ->first()?->forRecipient($input['email']))) {
                throw ValidationException::withMessages(['email' => 'Confira o email e abra um convite válido para continuar.']);
            }
            $user = User::query()->create([
                'name' => trim($input['name']),
                'email' => $input['email'],
                'password' => Hash::make($input['password']),
            ]);

            if ($invited) {
                return $user->refresh();
            }
            $this->createWorkspaceForUser->execute(
                $user, $input['workspace_name'], profileReminder: (bool) ($input['profile_reminder'] ?? false),
            );

            return $user;
        });
    }
}

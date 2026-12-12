<?php

namespace App\Providers;

use App\Actions\Jetstream\AddTeamMember;
use App\Actions\Jetstream\CreateTeam;
use App\Actions\Jetstream\DeleteTeam;
use App\Actions\Jetstream\DeleteUser;
use App\Actions\Jetstream\InviteTeamMember;
use App\Actions\Jetstream\RemoveTeamMember;
use App\Actions\Jetstream\UpdateTeamName;
use App\Http\Controllers\UserProfileController;
use App\Models\Token;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;
use Laravel\Jetstream\Http\Controllers\Inertia\UserProfileController as JetstreamUserProfileController;
use Laravel\Jetstream\Jetstream;
use Laravel\Passport\Passport;

class JetstreamServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Jetstream's own route for the profile then uses ours.
        $this->app->bind(JetstreamUserProfileController::class, UserProfileController::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configurePermissions();

        Jetstream::createTeamsUsing(CreateTeam::class);
        Jetstream::updateTeamNamesUsing(UpdateTeamName::class);
        Jetstream::addTeamMembersUsing(AddTeamMember::class);
        Jetstream::inviteTeamMembersUsing(InviteTeamMember::class);
        Jetstream::removeTeamMembersUsing(RemoveTeamMember::class);
        Jetstream::deleteTeamsUsing(DeleteTeam::class);
        Jetstream::deleteUsersUsing(DeleteUser::class);

        Jetstream::inertia()->whenRendering('Profile/Show', fn (Request $request, array $data) => array_merge($data, [
            'securityKeys' => $request->user()->passkeys()->latest('id')->get(['id', 'name', 'last_used_at', 'created_at'])
                ->map->only(['id', 'name', 'last_used_at', 'created_at']),
        ]));
    }

    /**
     * Configure the roles and permissions that are available within the application.
     */
    protected function configurePermissions(): void
    {
        Passport::useTokenModel(Token::class);
        // Define Passport scopes (used by /oauth/scopes and token issuance).
        // Must be an associative array: scope => description.
        $scopes = config('openid.passport.tokens_can', []);
        Passport::tokensCan($scopes);

        $tokenPermissions = array_keys($scopes);
        Jetstream::permissions($tokenPermissions);
        Jetstream::defaultApiTokenPermissions(in_array('openid', $tokenPermissions, true) ? ['openid'] : array_slice($tokenPermissions, 0, 1));

        Jetstream::role('admin', 'Administrator', [
            'create',
            'read',
            'update',
            'delete',
        ])->description('Administrator users can perform any action.');
        Jetstream::role('manager', 'Manager', [
            'create',
            'read',
            'update',
        ])->description('Manager users can link new users.');

        Jetstream::role('login', 'Login', [
            'read',
        ])->description('Users with this permission can authenticate to any of the team owner\'s apps.');
    }
}

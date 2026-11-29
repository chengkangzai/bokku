<?php

use App\Filament\SuperAdmin\Resources\Users\Pages\CreateUser;
use App\Filament\SuperAdmin\Resources\Users\Pages\EditUser;
use App\Filament\SuperAdmin\Resources\Users\Pages\ListUsers;
use App\Filament\SuperAdmin\Resources\Users\UserResource;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Hash;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->admin = User::factory()->create(['is_admin' => true]);
    Filament::setCurrentPanel('superadmin');
});

describe('panel access', function () {
    it('blocks a regular user from the super admin panel', function () {
        $this->actingAs(User::factory()->create(['is_admin' => false]))
            ->get(UserResource::getUrl('index', panel: 'superadmin'))
            ->assertForbidden();
    });

    it('redirects a guest to the super admin login', function () {
        $this->get(UserResource::getUrl('index', panel: 'superadmin'))
            ->assertRedirect();
    });

    it('lets an admin open the user list and edit pages', function () {
        $other = User::factory()->create();

        $this->actingAs($this->admin)
            ->get(UserResource::getUrl('index', panel: 'superadmin'))
            ->assertSuccessful();

        $this->actingAs($this->admin)
            ->get(UserResource::getUrl('edit', ['record' => $other], panel: 'superadmin'))
            ->assertSuccessful();
    });

    it('still lets a regular user into the main panel', function () {
        $this->actingAs(User::factory()->create(['is_admin' => false]))
            ->get('/admin')
            ->assertSuccessful();
    });
});

describe('managing users', function () {
    beforeEach(function () {
        $this->actingAs($this->admin);
    });

    it('lists every user', function () {
        $users = User::factory()->count(3)->create();

        livewire(ListUsers::class)
            ->assertCanSeeTableRecords($users->push($this->admin));
    });

    it('searches users by email', function () {
        $alice = User::factory()->create(['email' => 'alice@example.test']);
        $bob = User::factory()->create(['email' => 'bob@example.test']);

        livewire(ListUsers::class)
            ->searchTable('alice@')
            ->assertCanSeeTableRecords([$alice])
            ->assertCanNotSeeTableRecords([$bob]);
    });

    it('creates a user with a hashed password', function () {
        livewire(CreateUser::class)
            ->fillForm([
                'name' => 'New Person',
                'email' => 'new@example.test',
                'password' => 'Sup3r-Secret!',
                'password_confirmation' => 'Sup3r-Secret!',
                'is_admin' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $user = User::where('email', 'new@example.test')->sole();

        expect($user->name)->toBe('New Person')
            ->and($user->is_admin)->toBeTrue()
            ->and(Hash::check('Sup3r-Secret!', $user->password))->toBeTrue();
    });

    it('requires a password and a unique email on create', function () {
        livewire(CreateUser::class)
            ->fillForm([
                'name' => 'Dupe',
                'email' => $this->admin->email,
                'password' => null,
            ])
            ->call('create')
            ->assertHasFormErrors(['email' => 'unique', 'password' => 'required']);
    });

    it('rejects a password that does not match its confirmation', function () {
        livewire(CreateUser::class)
            ->fillForm([
                'name' => 'Mismatch',
                'email' => 'mismatch@example.test',
                'password' => 'Sup3r-Secret!',
                'password_confirmation' => 'Different-1!',
            ])
            ->call('create')
            ->assertHasFormErrors(['password' => 'confirmed']);
    });

    it('keeps the existing password when the field is left blank on edit', function () {
        $user = User::factory()->create(['password' => Hash::make('Original-Pass1')]);

        livewire(EditUser::class, ['record' => $user->getRouteKey()])
            ->assertSchemaStateSet(['email' => $user->email])
            ->fillForm(['name' => 'Renamed', 'password' => null])
            ->call('save')
            ->assertHasNoFormErrors();

        $user->refresh();

        expect($user->name)->toBe('Renamed')
            ->and(Hash::check('Original-Pass1', $user->password))->toBeTrue();
    });

    it('changes the password when a new one is entered on edit', function () {
        $user = User::factory()->create();

        livewire(EditUser::class, ['record' => $user->getRouteKey()])
            ->fillForm(['password' => 'Brand-New-Pass1', 'password_confirmation' => 'Brand-New-Pass1'])
            ->call('save')
            ->assertHasNoFormErrors();

        expect(Hash::check('Brand-New-Pass1', $user->refresh()->password))->toBeTrue();
    });

    it('deletes a user from the edit page', function () {
        $user = User::factory()->create();

        livewire(EditUser::class, ['record' => $user->getRouteKey()])
            ->callAction(DeleteAction::class);

        expect(User::find($user->id))->toBeNull();
    });
});

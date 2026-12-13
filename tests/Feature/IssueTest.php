<?php

use App\Filament\Resources\Events\Pages\CreateEvent;
use App\Filament\Resources\Events\Pages\EditEvent;
use App\Filament\Resources\Issues\Pages\CreateIssue;
use App\Filament\Resources\Issues\Pages\EditIssue;
use App\Filament\Resources\Issues\RelationManagers\EventsRelationManager;
use App\Models\Event;
use App\Models\Issue;
use App\Models\User;
use Database\Seeders\IssueSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;

beforeEach(function () {
    config(['filesystems.default' => 'private', 'filesystems.disks.s3.region' => null]);
    Storage::fake('private', ['visibility' => 'private'])->buildTemporaryUrlsUsing(
        fn (string $path, DateTimeInterface $expiration): string => 'https://photos.example.test/'.$path.'?expires='.$expiration->getTimestamp(),
    );
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

test('editors create issues with unique permanent addresses and publish them', function () {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(CreateIssue::class)
        ->fillForm(['name' => 'Christmas 2026'])
        ->call('create')
        ->assertHasNoFormErrors();

    $issue = Issue::sole();
    expect($issue->slug)->toBe('christmas-2026')
        ->and($issue->is_published)->toBeFalse();

    Livewire::test(EditIssue::class, ['record' => $issue->id])
        ->fillForm(['name' => 'Our year', 'is_published' => true])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($issue->fresh()->slug)->toBe('christmas-2026');
    $this->get('/issues/christmas-2026')->assertForbidden();

    $duplicate = Issue::factory()->create(['name' => 'Christmas 2026']);
    expect($duplicate->slug)->toBe('christmas-2026-2');
});

test('issue passwords use Laravel hashing and are hidden from serialization', function () {
    $issue = Issue::factory()->create(['password' => 'winter-family-2026']);
    $stored = $issue->fresh()->getRawOriginal('password');

    expect($stored)->not->toBe('winter-family-2026')
        ->and(Hash::check('winter-family-2026', $stored))->toBeTrue()
        ->and(Hash::check('incorrect-password', $stored))->toBeFalse()
        ->and($issue->toArray())->not->toHaveKey('password')
        ->and($issue->toJson())->not->toContain($stored);
});

test('editors can select replace and clear the current issue on create and edit', function () {
    $this->actingAs(User::factory()->admin()->create());
    $previous = Issue::factory()->create(['is_current' => true]);

    Livewire::test(CreateIssue::class)
        ->fillForm(['name' => '2026', 'is_current' => true])
        ->call('create')->assertHasNoFormErrors();
    $issue = Issue::where('slug', '2026')->firstOrFail();
    expect($previous->fresh()->is_current)->toBeFalse()
        ->and($issue->is_current)->toBeTrue();
    $this->get('/')->assertRedirect('/issues/2026');

    Livewire::test(EditIssue::class, ['record' => $previous->id])
        ->fillForm(['is_current' => true])->call('save')->assertHasNoFormErrors();
    expect($issue->fresh()->is_current)->toBeFalse()
        ->and(Issue::where('is_current', true)->sole()->id)->toBe($previous->id);

    Livewire::test(EditIssue::class, ['record' => $previous->id])
        ->fillForm(['is_current' => false])->call('save')->assertHasNoFormErrors();
    $this->get('/')->assertNotFound();
});

test('the database rejects a second current issue even when model saves are bypassed', function () {
    Issue::factory()->create(['is_current' => true]);
    $other = Issue::factory()->create();

    expect(fn () => Issue::whereKey($other->id)->update(['is_current' => true]))
        ->toThrow(UniqueConstraintViolationException::class);
});

test('a failed current issue save preserves the previous selection', function () {
    $previous = Issue::factory()->create(['is_current' => true]);
    $other = Issue::factory()->create();
    $other->slug = $previous->slug;

    expect(fn () => $other->update(['is_current' => true]))
        ->toThrow(UniqueConstraintViolationException::class);
    expect($previous->fresh()->is_current)->toBeTrue();
});

test('editors set replace and preserve issue passwords without receiving the hash', function () {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(CreateIssue::class)
        ->fillForm(['name' => '2026', 'password' => 'first-family-password'])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertSet('data.password', null);

    $issue = Issue::sole();
    $originalHash = $issue->password;
    expect(Hash::check('first-family-password', $originalHash))->toBeTrue();

    Livewire::test(EditIssue::class, ['record' => $issue->id])
        ->assertSet('data.password', null)
        ->assertDontSee($originalHash)
        ->fillForm(['name' => 'Renamed issue', 'password' => ''])
        ->call('save')
        ->assertHasNoFormErrors();
    expect($issue->fresh()->password)->toBe($originalHash);

    Livewire::test(EditIssue::class, ['record' => $issue->id])
        ->fillForm(['password' => 'replacement-family-password'])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertSet('data.password', null)
        ->assertSee('When published, readers must enter this issue’s password.');

    $newHash = $issue->fresh()->password;
    expect(Hash::check('replacement-family-password', $newHash))->toBeTrue()
        ->and(Hash::check('first-family-password', $newHash))->toBeFalse();
});

test('publishing guidance follows saved and unsaved issue passwords', function (bool $editing, bool $hasPassword) {
    $this->actingAs(User::factory()->admin()->create());
    $issue = $editing ? Issue::factory()->create([
        'password' => $hasPassword ? 'existing-family-password' : null,
    ]) : null;

    $form = $issue
        ? Livewire::test(EditIssue::class, ['record' => $issue->id])
        : Livewire::test(CreateIssue::class);

    $savedGuidance = $hasPassword
        ? 'When published, readers must enter this issue’s password.'
        : 'Readers cannot open this issue until you set a password, even when published.';
    $pendingGuidance = 'After saving, readers will need the new issue password when this issue is published.';

    $form->assertSee($savedGuidance)
        ->assertDontSee($pendingGuidance)
        ->assertDontSee('There is no family password gate yet.')
        ->assertDontSee('Viewer password protection is not enabled yet.')
        ->fillForm(['password' => 'replacement-family-password'])
        ->assertSee($pendingGuidance)
        ->assertDontSee($savedGuidance)
        ->fillForm(['password' => ''])
        ->assertSee($savedGuidance)
        ->assertDontSee($pendingGuidance);
})->with([
    'new issue' => [false, false],
    'existing issue without a password' => [true, false],
    'existing password retained when the field is cleared' => [true, true],
]);

test('issue passwords follow the account policy and bcrypt byte maximum', function (string $password, bool $valid, string $environment = 'testing') {
    app()->instance('env', $environment);
    $this->actingAs(User::factory()->admin()->create());
    $form = Livewire::test(CreateIssue::class)
        ->set('data.name', '2026')
        ->set('data.password', $password)
        ->call('create');

    if ($valid) {
        $form->assertHasNoFormErrors();
        expect(Hash::check($password, Issue::sole()->password))->toBeTrue();
    } else {
        $form->assertHasFormErrors(['password']);
        expect(Issue::count())->toBe(0);
    }
})->with([
    'too short' => ['1234567', false],
    'eight characters' => ['12345678', false],
    'minimum length' => ['123456789', true],
    '72 bytes' => [str_repeat('é', 36), true],
    '73 bytes' => [str_repeat('a', 73), false],
    'multibyte overflow' => [str_repeat('é', 37), false],
    'production rejects eight characters' => ['12345678', false, 'production'],
    'production accepts numbers only' => ['123456789', true, 'production'],
    'production accepts lowercase only' => ['abcdefghi', true, 'production'],
]);

test('editors upload photos and create an event directly inside an issue', function () {
    $this->actingAs(User::factory()->admin()->create());
    $issue = Issue::factory()->create();

    Livewire::test(EventsRelationManager::class, [
        'ownerRecord' => $issue,
        'pageClass' => EditIssue::class,
    ])
        ->callAction(TestAction::make('create')->table(), data: [
            'name' => 'Beach week',
            'title' => 'Sandy feet. Full hearts.',
            'body' => '<p>A week together by the water.</p>',
            'photos' => [
                ['path' => [UploadedFile::fake()->image('beach.jpg')], 'alt' => 'Walking on the beach', 'caption' => 'Our favorite evening'],
                ['path' => [UploadedFile::fake()->image('shells.png')], 'alt' => 'Shells in the sand', 'caption' => 'Treasures'],
            ],
        ])
        ->assertHasNoFormErrors();

    $event = $issue->events()->sole();
    expect($event->name)->toBe('Beach week')
        ->and(array_column($event->photos, 'alt'))->toBe(['Walking on the beach', 'Shells in the sand']);
    foreach ($event->photos as $photo) {
        Storage::disk()->assertExists($photo['path']);
        expect(Storage::disk()->getVisibility($photo['path']))->toBe('private');
    }

    Livewire::test(EditEvent::class, ['record' => $event->id])
        ->fillForm(['title' => 'A new headline'])
        ->call('save')
        ->assertHasNoFormErrors();
    expect($event->fresh()->title)->toBe('A new headline')
        ->and($event->fresh()->photos)->toBe($event->photos);

    Livewire::test(EditEvent::class, ['record' => $event->id])
        ->fillForm(['photos' => array_map(fn (array $photo) => [...$photo, 'path' => [$photo['path']]], array_reverse($event->photos))])
        ->call('save')
        ->assertHasNoFormErrors();
    expect(array_column($event->fresh()->photos, 'alt'))->toBe(['Shells in the sand', 'Walking on the beach']);
});

test('editors reuse reorder and remove events without changing another issue', function () {
    $this->actingAs(User::factory()->admin()->create());
    $issue = Issue::factory()->create();
    $other = Issue::factory()->create();
    [$first, $second, $third] = Event::factory()->count(3)->create()->all();
    $issue->events()->attach([$first->id, $second->id]);
    $other->events()->attach([$second->id, $first->id]);

    $editor = Livewire::test(EventsRelationManager::class, [
        'ownerRecord' => $issue,
        'pageClass' => EditIssue::class,
    ]);
    $editor->callAction(TestAction::make('attach')->table(), data: ['recordId' => $third->id])
        ->assertHasNoFormErrors();
    expect($issue->events()->pluck('events.id')->all())->toBe([$first->id, $second->id, $third->id]);

    $editor->call('reorderTable', [$third->id, $first->id, $second->id]);
    expect($issue->events()->pluck('events.id')->all())->toBe([$third->id, $first->id, $second->id])
        ->and($other->events()->pluck('events.id')->all())->toBe([$second->id, $first->id]);

    $editor->callAction(TestAction::make('detach')->table($first));
    expect($issue->events()->pluck('events.id')->all())->toBe([$third->id, $second->id])
        ->and($other->events()->pluck('events.id')->all())->toBe([$second->id, $first->id])
        ->and(Event::count())->toBe(3);

    expect(Gate::allows('delete', $first))->toBeFalse();
    $other->delete();
    expect(Gate::allows('delete', $first))->toBeTrue()
        ->and(Event::count())->toBe(3);
});

test('issue pages hide drafts and return ordered sanitized stories with protected photos', function () {
    $draft = Issue::factory()->create(['name' => '2026', 'password' => 'family-preview-password']);
    $this->get('/issues/2026')->assertNotFound();
    $this->get('/issues/2026?preview=1')->assertNotFound();
    $this->get('/issues/missing')->assertNotFound();
    $this->get('/issues/2026/preview')->assertRedirect('/admin/login');

    $this->actingAs(User::factory()->admin()->create())
        ->get('/issues/2026/preview')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('preview', true)->has('issue.events', 0)->missing('issue.password')
            ->where('issue.publication_name', 'The Six Family')
            ->where('issue.cover_headline', "A year to\nhold on to")
            ->where('issue.cover_introduction', 'The moments, big and small, that made our 2026.')
            ->where('issue.last_word', null)
            ->where('issue.cover_photo', null));
    $this->get('/issues/2026')->assertNotFound();

    $first = Event::factory()->create(['body' => '<p>A <strong>real</strong> story.</p><script>alert(1)</script>']);
    $second = Event::factory()->create();
    $draft->events()->attach($first, ['position' => 5]);
    $draft->events()->attach($second, ['position' => 2]);
    $draft->update(['is_published' => true]);
    auth()->logout();
    $this->post('/issues/2026/login', ['password' => 'family-preview-password'])->assertSessionHasNoErrors();

    $this->get('/issues/2026')
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertInertia(fn (Assert $page) => $page
            ->component('issues/show')
            ->where('preview', false)
            ->missing('issue.password')
            ->has('issue.events', 2)
            ->where('issue.events.0.id', $second->id)
            ->where('issue.events.1.id', $first->id)
            ->where('issue.events.1.body', fn (string $body) => str_contains($body, '<strong>real</strong>') && ! str_contains($body, '<script'))
            ->where('issue.events.1.photos.0.alt', 'A family memory')
            ->where('issue.events.1.photos.0.src', route('issues.photos.show', [$draft->slug, $first->id, 0]))
            ->missing('issue.events.1.photos.0.path'));
});

test('event photo counts match the supported compositions', function (int $count) {
    $photo = ['path' => 'events/example.webp', 'alt' => 'A memory'];
    if ($count === 5) {
        expect(fn () => Event::factory()->create(['photos' => array_fill(0, $count, $photo)]))
            ->toThrow(ValidationException::class);
    } else {
        $event = Event::factory()->create(['photos' => array_fill(0, $count, $photo)]);
        expect($event->fresh()->photos)->toHaveCount($count);
    }
})->with([0, 1, 2, 3, 4, 5]);

test('editors focus existing photographs without replacing private originals', function () {
    $this->actingAs(User::factory()->admin()->create());
    $issue = Issue::factory()->create(['cover_photo_path' => 'issues/existing.jpg']);
    $event = Event::factory()->create();
    $issue->events()->attach($event);
    $original = $event->photos[0];
    Storage::disk()->put($original['path'], 'original event bytes');
    Storage::disk()->put($issue->cover_photo_path, 'original cover bytes');

    $this->get('/issues/'.$issue->slug.'/preview')->assertInertia(fn (Assert $page) => $page
        ->where('issue.cover_photo.focalPoint', ['x' => 50, 'y' => 50])
        ->where('issue.cover_photo.showEntirePhoto', false)
        ->where('issue.events.0.photos.0.showEntirePhoto', false)
        ->where('issue.events.0.photos.0.focalPoint', ['x' => 50, 'y' => 50]));

    Livewire::test(EditEvent::class, ['record' => $event->id])
        ->fillForm(['photos' => [[...$original, 'path' => [$original['path']], 'focal_point' => ['x' => 82, 'y' => 23]]]])
        ->call('save')->assertHasNoFormErrors();
    Livewire::test(EditIssue::class, ['record' => $issue->id])
        ->fillForm(['cover_focal_point' => ['x' => 12, 'y' => 74]])
        ->call('save')->assertHasNoFormErrors();

    expect($event->fresh()->photos[0])->toEqual([...$original, 'focal_point' => ['x' => 82, 'y' => 23], 'show_entire_photo' => false])
        ->and($issue->fresh()->cover_photo_path)->toBe('issues/existing.jpg')
        ->and(Storage::disk()->get($original['path']))->toBe('original event bytes')
        ->and(Storage::disk()->get('issues/existing.jpg'))->toBe('original cover bytes')
        ->and(Storage::disk()->getVisibility($original['path']))->toBe('private');

    $this->get('/issues/'.$issue->slug.'/preview')->assertInertia(fn (Assert $page) => $page
        ->where('issue.cover_photo.focalPoint', ['x' => 12, 'y' => 74])
        ->where('issue.events.0.photos.0.focalPoint', ['x' => 82, 'y' => 23])
        ->missing('issue.events.0.photos.0.path'));

    $photos = [...$event->fresh()->photos, ['path' => 'events/second.jpg', 'alt' => 'Second photo', 'caption' => null, 'focal_point' => ['x' => 0, 'y' => 100], 'show_entire_photo' => true]];
    $event->update(['photos' => $photos]);
    Storage::disk()->put('events/second.jpg', 'second original');
    Livewire::test(EditEvent::class, ['record' => $event->id])
        ->fillForm(['photos' => array_map(fn (array $photo) => [...$photo, 'path' => [$photo['path']]], array_reverse($photos))])
        ->call('save')->assertHasNoFormErrors();
    expect($event->fresh()->photos)->toEqual(array_reverse($photos));

    foreach ([true, false] as $showEntirePhoto) {
        $saved = $event->fresh()->photos;
        $saved[1]['show_entire_photo'] = $showEntirePhoto;
        Livewire::test(EditEvent::class, ['record' => $event->id])
            ->fillForm(['photos' => array_map(fn (array $photo) => [...$photo, 'path' => [$photo['path']]], $saved)])
            ->call('save')->assertHasNoFormErrors();
        Livewire::test(EditIssue::class, ['record' => $issue->id])
            ->fillForm(['cover_show_entire_photo' => $showEntirePhoto])
            ->call('save')->assertHasNoFormErrors();

        expect($event->fresh()->photos)->toEqual($saved)
            ->and($issue->fresh()->cover_focal_point)->toBe(['x' => 12, 'y' => 74])
            ->and($issue->fresh()->cover_photo_path)->toBe('issues/existing.jpg')
            ->and(Storage::disk()->get($original['path']))->toBe('original event bytes')
            ->and(Storage::disk()->get('issues/existing.jpg'))->toBe('original cover bytes')
            ->and(Storage::disk()->getVisibility($original['path']))->toBe('private');

        $assertPhotos = fn (Assert $page) => $page
            ->where('issue.cover_photo.showEntirePhoto', $showEntirePhoto)
            ->where('issue.cover_photo.focalPoint', ['x' => 12, 'y' => 74])
            ->where('issue.events.0.photos.0.showEntirePhoto', true)
            ->where('issue.events.0.photos.1.showEntirePhoto', $showEntirePhoto)
            ->where('issue.events.0.photos.1.focalPoint', ['x' => 82, 'y' => 23])
            ->missing('issue.events.0.photos.1.path');
        $this->get('/issues/'.$issue->slug.'/preview')->assertInertia($assertPhotos);
        $issue->update(['is_published' => true, 'password' => 'family-photo-password']);
        $this->post('/issues/'.$issue->slug.'/login', ['password' => 'family-photo-password'])->assertSessionHasNoErrors();
        $this->get('/issues/'.$issue->slug)->assertInertia($assertPhotos);
    }
});

test('photo focus rejects invalid coordinates', function (array $point) {
    $this->actingAs(User::factory()->admin()->create());
    $event = Event::factory()->create();
    $photo = $event->photos[0];
    Storage::disk()->put($photo['path'], 'original');
    Livewire::test(EditEvent::class, ['record' => $event->id])
        ->fillForm(['photos' => [[...$photo, 'path' => [$photo['path']], 'focal_point' => $point]]])
        ->call('save')->assertHasFormErrors(['photos.0.focal_point']);
    $issue = Issue::factory()->create();
    Livewire::test(EditIssue::class, ['record' => $issue->id])
        ->fillForm(['cover_focal_point' => $point])
        ->call('save')->assertHasFormErrors(['cover_focal_point']);
})->with([
    'past left edge' => [['x' => -1, 'y' => 50]],
    'past bottom edge' => [['x' => 50, 'y' => 101]],
    'empty axis' => [['x' => 20, 'y' => null]],
    'non numeric' => [['x' => 'left', 'y' => 50]],
]);

test('editors create events without photos and add or remove photos later', function () {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(CreateEvent::class)
        ->fillForm(['name' => 'Beach week', 'title' => 'Our week away', 'body' => '<p>A story in progress.</p>'])
        ->call('create')->assertHasNoFormErrors();
    $event = Event::sole();
    expect($event->photos)->toBe([]);

    Livewire::test(EditEvent::class, ['record' => $event->id])
        ->fillForm(['photos' => [['path' => [UploadedFile::fake()->image('beach.jpg')], 'alt' => 'A day at the beach']]])
        ->call('save')->assertHasNoFormErrors();
    expect($event->fresh()->photos)->toHaveCount(1);

    Livewire::test(EditEvent::class, ['record' => $event->id])
        ->fillForm(['photos' => []])
        ->call('save')->assertHasNoFormErrors();
    expect($event->fresh()->photos)->toBe([]);

    $issue = Issue::factory()->create();
    Livewire::test(EventsRelationManager::class, ['ownerRecord' => $issue, 'pageClass' => EditIssue::class])
        ->callAction(TestAction::make('create')->table(), data: [
            'name' => 'Winter plans', 'title' => 'Looking ahead', 'body' => '<p>More to come.</p>',
        ])->assertHasNoFormErrors();
    expect($issue->events()->sole()->photos)->toBe([]);

    $withoutPhotos = Event::create(['name' => 'Spring', 'title' => 'Spring days', 'body' => '<p>Our plans.</p>']);
    expect($withoutPhotos->fresh()->photos)->toBe([]);
});

test('issue pages and previews omit imageless events until photos are added', function () {
    $issue = Issue::factory()->published()->create(['password' => 'family-event-password']);
    $pending = Event::factory()->create(['photos' => []]);
    $ready = Event::factory()->create();
    $issue->events()->attach($pending, ['position' => 1]);
    $issue->events()->attach($ready, ['position' => 2]);

    $this->post('/issues/'.$issue->slug.'/login', ['password' => 'family-event-password'])->assertSessionHasNoErrors();
    $this->get('/issues/'.$issue->slug)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('issue.events', 1)->where('issue.events.0.id', $ready->id));
    $this->actingAs(User::factory()->admin()->create());
    $this->get('/issues/'.$issue->slug.'/preview')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('issue.events', 1)->where('issue.events.0.id', $ready->id));

    $pending->update(['photos' => $ready->photos]);
    $this->get('/issues/'.$issue->slug)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('issue.events', 2)->where('issue.events.0.id', $pending->id)->where('issue.events.1.id', $ready->id));

    $pending->update(['photos' => []]);
    $ready->update(['photos' => []]);
    $this->get('/issues/'.$issue->slug)->assertOk()->assertInertia(fn (Assert $page) => $page->has('issue.events', 0));
});

test('the event form rejects incomplete photos and non-image uploads', function () {
    $this->actingAs(User::factory()->admin()->create());
    $form = Livewire::test(CreateEvent::class);
    $form->fillForm(['name' => 'Test', 'title' => 'Headline', 'body' => '<p>Story</p>', 'photos' => [['path' => [], 'alt' => '']]])
        ->call('create')->assertHasFormErrors(['photos.0.path', 'photos.0.alt'])
        ->fillForm(['photos' => [['path' => [UploadedFile::fake()->create('document.pdf', 5, 'application/pdf')], 'alt' => '']]])
        ->call('create')->assertHasFormErrors(['photos.0.path', 'photos.0.alt']);
    expect(Event::count())->toBe(0);
});

test('editors cannot substitute a photo path belonging to another event', function () {
    $this->actingAs(User::factory()->admin()->create());
    $event = Event::factory()->create();
    Storage::disk()->put($event->photos[0]['path'], 'original');
    Storage::disk()->put('events/someone-else.jpg', 'other photo');

    Livewire::test(EditEvent::class, ['record' => $event->id])
        ->fillForm(['photos' => [['path' => ['events/someone-else.jpg'], 'alt' => 'Substituted']]])
        ->call('save')
        ->assertHasFormErrors(['photos.0.path']);

    expect($event->fresh()->photos[0]['alt'])->toBe('A family memory');
});

test('sample issue seeding adds complete issues without changing existing data', function () {
    $this->seed(IssueSeeder::class);
    $issue = Issue::sole();
    expect($issue->slug)->toBe('2026')->and($issue->is_published)->toBeFalse()
        ->and($issue->password)->not->toBe('password')
        ->and(Hash::check('password', $issue->password))->toBeTrue()
        ->and($issue->show_last_word)->toBeTrue()
        ->and($issue->last_word_title)->toBe("A note from\nthe family")
        ->and($issue->last_word_body)->toContain('What a gift to look back on another year together.', 'Wishing you a peaceful Christmas and a new year full of good things.')
        ->and($issue->events->map(fn (Event $event) => count($event->photos))->all())->toBe([1, 2, 3, 4, 1, 2, 3, 4, 1, 2, 3, 4]);
    $event = $issue->events->first();
    $event->update(['title' => 'Our own headline']);
    $issue->update([
        'password' => 'our-own-password',
        'show_last_word' => false,
        'last_word_body' => '<p>Our own closing letter.</p>',
    ]);
    $passwordHash = $issue->password;
    $this->seed(IssueSeeder::class);
    $next = Issue::where('slug', '2026-2')->sole();
    expect(Issue::count())->toBe(2)->and(Event::count())->toBe(24)
        ->and($next->events)->toHaveCount(12)
        ->and(Hash::check('password', $next->password))->toBeTrue()
        ->and($next->show_last_word)->toBeTrue()
        ->and($next->last_word_body)->toContain('What a gift to look back on another year together.')
        ->and($next->events->first()->photos[0]['path'])->not->toBe($event->photos[0]['path'])
        ->and($issue->fresh()->password)->toBe($passwordHash)
        ->and(Hash::check('our-own-password', $issue->fresh()->password))->toBeTrue()
        ->and($issue->fresh()->show_last_word)->toBeFalse()
        ->and($issue->fresh()->last_word_body)->toBe('<p>Our own closing letter.</p>')
        ->and($event->fresh()->title)->toBe('Our own headline');
});

test('editors create and edit issue headers with private cover photographs', function () {
    $this->actingAs(User::factory()->admin()->create());
    $header = [
        'publication_name' => 'The Six Gazette',
        'motto' => 'Small moments. Lasting memories.',
        'edition_description' => 'Our holiday edition',
        'left_navigation_label' => 'Our stories',
        'right_navigation_label' => 'With gratitude',
        'cover_photo_alt' => 'Our family at the beach',
        'cover_headline' => "Days by\nthe sea",
        'cover_introduction' => 'Our favorite memories from {year}.',
        'cover_link_label' => 'Read our stories',
    ];

    Livewire::test(CreateIssue::class)
        ->fillForm([...$header, 'name' => '2026', 'password' => 'family-header-password', 'cover_photo_path' => [UploadedFile::fake()->image('cover.jpg')]])
        ->call('create')
        ->assertHasNoFormErrors();

    $issue = Issue::sole();
    expect($issue->only(array_keys($header)))->toBe($header);
    Storage::disk()->assertExists($issue->cover_photo_path);
    expect(Storage::disk()->getVisibility($issue->cover_photo_path))->toBe('private');
    $originalPhoto = $issue->cover_photo_path;

    Livewire::test(EditIssue::class, ['record' => $issue->id])
        ->fillForm(['name' => '2027', 'motto' => 'Another year together.', 'is_published' => true])
        ->call('save')
        ->assertHasNoFormErrors();
    expect($issue->fresh()->cover_photo_path)->toBe($originalPhoto)
        ->and($issue->fresh()->slug)->toBe('2026');

    auth()->logout();
    $this->post('/issues/2026/login', ['password' => 'family-header-password'])->assertSessionHasNoErrors();
    $this->get('/issues/2026')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('preview', false)
        ->where('issue.name', '2027')
        ->where('issue.publication_name', 'The Six Gazette')
        ->where('issue.motto', 'Another year together.')
        ->where('issue.edition_description', 'Our holiday edition')
        ->where('issue.left_navigation_label', 'Our stories')
        ->where('issue.right_navigation_label', 'With gratitude')
        ->where('issue.cover_headline', "Days by\nthe sea")
        ->where('issue.cover_introduction', 'Our favorite memories from 2027.')
        ->where('issue.cover_link_label', 'Read our stories')
        ->where('issue.cover_photo.alt', 'Our family at the beach')
        ->where('issue.cover_photo.src', route('issues.cover', $issue->slug))
        ->missing('issue.cover_photo_path'));

    $this->actingAs(User::first());
    Livewire::test(EditIssue::class, ['record' => $issue->id])
        ->fillForm(['cover_photo_path' => [UploadedFile::fake()->image('replacement.png')]])
        ->call('save')->assertHasNoFormErrors();
    expect($issue->fresh()->cover_photo_path)->not->toBe($originalPhoto);
    Storage::disk()->assertExists($issue->fresh()->cover_photo_path);

    Livewire::test(EditIssue::class, ['record' => $issue->id])
        ->fillForm(['cover_photo_path' => []])
        ->call('save')->assertHasNoFormErrors();
    expect($issue->fresh()->cover_photo_path)->toBeNull();
    $this->get('/issues/2026/preview')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('preview', true)->where('issue.cover_photo', null)
        ->where('issue.cover_introduction', 'Our favorite memories from 2027.'));
});

test('the issue header form rejects invalid content and substituted cover paths', function () {
    $this->actingAs(User::factory()->admin()->create());
    $issue = Issue::factory()->create(['cover_photo_path' => 'issues/original.jpg']);
    Storage::disk()->put('issues/original.jpg', 'original');
    Storage::disk()->put('issues/someone-else.jpg', 'other');

    Livewire::test(EditIssue::class, ['record' => $issue->id])
        ->fillForm(['cover_photo_path' => ['issues/someone-else.jpg']])
        ->call('save')->assertHasFormErrors(['cover_photo_path']);
    expect($issue->fresh()->cover_photo_path)->toBe('issues/original.jpg');

    Livewire::test(CreateIssue::class)
        ->fillForm([
            'name' => '2026',
            'publication_name' => '',
            'cover_photo_alt' => '',
            'cover_headline' => str_repeat('a', 256),
            'cover_introduction' => str_repeat('a', 2001),
            'cover_photo_path' => [UploadedFile::fake()->create('document.pdf', 5, 'application/pdf')],
        ])
        ->call('create')
        ->assertHasFormErrors(['publication_name', 'cover_photo_alt', 'cover_headline', 'cover_introduction', 'cover_photo_path']);
    expect(Issue::count())->toBe(1);
});

test('editors write edit and hide the optional Last Word without losing the letter', function () {
    $this->actingAs(User::factory()->admin()->create());
    $letter = [
        'show_last_word' => true,
        'last_word_title' => "A little note\nfrom home",
        'last_word_salutation' => 'Dear loved ones,',
        'last_word_body' => '<p>Thank you for a <strong>wonderful</strong> year.</p>',
        'last_word_sign_off' => 'With gratitude,',
        'last_word_signature' => 'Alex and family',
    ];

    Livewire::test(CreateIssue::class)
        ->fillForm(['name' => '2026', 'password' => 'family-letter-password', 'show_last_word' => true, 'last_word_body' => null])
        ->call('create')->assertHasFormErrors(['last_word_body'])
        ->fillForm($letter)
        ->call('create')->assertHasNoFormErrors();
    $issue = Issue::sole();
    expect($issue->only(array_keys($letter)))->toBe($letter);

    Livewire::test(EditIssue::class, ['record' => $issue->id])
        ->fillForm(['name' => '2027', 'is_published' => true, 'last_word_title' => "Until next time,\nfriends"])
        ->call('save')->assertHasNoFormErrors();
    $this->get('/issues/2026/preview')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('preview', true)->where('issue.last_word.title', "Until next time,\nfriends"));
    auth()->logout();
    $this->post('/issues/2026/login', ['password' => 'family-letter-password'])->assertSessionHasNoErrors();
    $this->get('/issues/2026')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('issue.name', '2027')
        ->where('issue.last_word.title', "Until next time,\nfriends")
        ->where('issue.last_word.salutation', 'Dear loved ones,')
        ->where('issue.last_word.sign_off', 'With gratitude,')
        ->where('issue.last_word.signature', 'Alex and family')
        ->where('issue.last_word.body', '<p>Thank you for a <strong>wonderful</strong> year.</p>'));

    $this->actingAs(User::first());
    Livewire::test(EditIssue::class, ['record' => $issue->id])
        ->fillForm(['show_last_word' => false])
        ->call('save')->assertHasNoFormErrors();
    expect($issue->fresh()->last_word_body)->toBe($letter['last_word_body']);
    $this->get('/issues/2026')->assertOk()->assertInertia(fn (Assert $page) => $page->where('issue.last_word', null));

    Livewire::test(EditIssue::class, ['record' => $issue->id])
        ->fillForm(['show_last_word' => true, 'last_word_signature' => '', 'publication_name' => 'Our Family Gazette'])
        ->call('save')->assertHasNoFormErrors();
    $this->get('/issues/2026')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('issue.last_word.signature', 'Our Family Gazette')
        ->where('issue.last_word.title', "Until next time,\nfriends"));
});

test('issue pages sanitize Last Word rich text before sending it to readers', function () {
    $issue = Issue::factory()->published()->create([
        'password' => 'family-letter-password',
        'show_last_word' => true,
        'last_word_body' => '<p>With <em>love</em>.</p><script>alert(1)</script><img src="x" onerror="alert(1)">',
    ]);
    $this->post('/issues/'.$issue->slug.'/login', ['password' => 'family-letter-password'])->assertSessionHasNoErrors();
    $this->get('/issues/'.$issue->slug)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('issue.last_word.body', fn (string $body) => str_contains($body, '<em>love</em>') && ! str_contains($body, '<script') && ! str_contains($body, 'onerror')));
});

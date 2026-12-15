<?php

use App\Models\Event;
use App\Models\Issue;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia as Assert;

test('guests receive only a login page and cannot fetch issue content or photographs', function () {
    $issue = Issue::factory()->published()->create([
        'password' => 'invitation-password',
        'cover_photo_path' => 'issues/private-cover.jpg',
        'cover_headline' => 'Private headline',
        'last_word_body' => '<p>Private letter</p>',
    ]);
    $event = Event::factory()->create(['body' => '<p>Private story</p>']);
    $issue->events()->attach($event);
    $base = '/issues/'.$issue->slug;

    foreach ([$base, $base.'/cover', $base.'/card', $base.'/card?download=1', $base.'/events/'.$event->id.'/photos/0'] as $url) {
        $this->get($url)->assertRedirect($base.'/login')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertDontSee('Private story')->assertDontSee('Private headline');
    }
    $this->get($base, [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => Inertia::getVersion(),
        'X-Inertia-Partial-Data' => 'issue',
    ])
        ->assertRedirect($base.'/login');
    $this->getJson($base)->assertRedirect($base.'/login');
    $this->get($base.'/login')->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertInertia(fn (Assert $page) => $page->component('issues/login')
            ->missing('issue')->where('loginUrl', url($base.'/login')))
        ->assertDontSee($issue->password)->assertDontSee('private-cover.jpg')
        ->assertDontSee('Private letter')->assertDontSee('Private story');
});

test('password authorization is per issue and never grants admin or draft access', function () {
    $issue = Issue::factory()->published()->create(['password' => 'shared-password']);
    $other = Issue::factory()->published()->create(['password' => 'shared-password']);
    $draft = Issue::factory()->create(['password' => 'shared-password']);

    $this->post('/issues/'.$issue->slug.'/login', ['password' => 'shared-password'])
        ->assertRedirect('/issues/'.$issue->slug);
    $this->get('/issues/'.$issue->slug)->assertOk();
    $this->get('/issues/'.$other->slug)->assertRedirect('/issues/'.$other->slug.'/login');
    $this->get('/issues/'.$issue->slug.'/preview')->assertRedirect('/admin/login');
    $this->get('/admin')->assertRedirect('/admin/login');
    $this->post('/issues/'.$draft->slug.'/login', ['password' => 'shared-password'])->assertNotFound();
    $this->get('/issues/'.$draft->slug.'/login')->assertNotFound();
    $this->get('/issues/'.$draft->slug)->assertNotFound();
});

test('invalid passwords are not remembered and repeated guesses are throttled', function () {
    $this->freezeTime();
    $issue = Issue::factory()->published()->create(['password' => 'correct-password']);
    $url = '/issues/'.$issue->slug.'/login';

    foreach (range(1, 5) as $attempt) {
        $this->from($url)->post($url, ['password' => 'wrong-password'])
            ->assertRedirect($url)->assertSessionHasErrors('password');
    }
    expect(session()->getOldInput('password'))->toBeNull();
    $this->get('/issues/'.$issue->slug)->assertRedirect($url);
    $this->post($url, ['password' => 'correct-password'])->assertSessionHasErrors([
        'password' => 'Too many attempts. Please try again in 60 seconds.',
    ]);
    $this->travel(61)->seconds();
    $this->post($url, ['password' => 'correct-password'])->assertSessionHasNoErrors();
    $this->get('/issues/'.$issue->slug)->assertOk();
});

test('reader access survives session expiry and browser restarts without extending admin access', function () {
    $this->freezeTime();
    config(['session.driver' => 'database', 'session.lifetime' => 120, 'session.expire_on_close' => false, 'session.secure' => true]);
    $issue = Issue::factory()->published()->create(['password' => 'invitation-password']);
    $admin = User::factory()->admin()->create();
    $base = '/issues/'.$issue->slug;
    $this->withSession([auth()->guard('web')->getName() => $admin->id]);
    $response = $this->post($base.'/login', ['password' => 'invitation-password']);
    $this->assertAuthenticatedAs($admin);

    $name = 'issue_access_'.$issue->id;
    $cookie = $response->getCookie($name, false);
    expect($cookie)->not->toBeNull()
        ->and($cookie->getExpiresTime())->toBe(now()->getTimestamp() + 604800)
        ->and($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->isSecure())->toBeTrue()
        ->and($cookie->getSameSite())->toBe('lax')
        ->and($response->getCookie(config('session.cookie'))->getExpiresTime())
        ->toBe(now()->addMinutes(120)->getTimestamp());
    $this->withUnencryptedCookies([
        $name => $cookie->getValue(),
        config('session.cookie') => $response->getCookie(config('session.cookie'), false)->getValue(),
    ]);

    // Clear only the in-process state; the database session must expire on its own.
    session()->flush();
    auth()->forgetGuards();
    $this->travel(121)->minutes();
    $this->get($base)->assertOk()->assertCookieMissing($name);
    $this->assertGuest();
    $this->get('/admin')->assertRedirect('/admin/login');

    // A reopened browser sends the persistent reader cookie without a session cookie.
    $this->withUnencryptedCookie(config('session.cookie'), '');
    session()->flush();
    auth()->forgetGuards();
    $this->travel(6)->days();
    $this->get($base)->assertOk()->assertCookieMissing($name);
    $this->get($base.'/preview')->assertRedirect('/admin/login');
});

test('authorization expires exactly seven days after login even with continued use', function () {
    $this->freezeTime();
    $issue = Issue::factory()->published()->create(['password' => 'invitation-password']);
    $base = '/issues/'.$issue->slug;
    $name = 'issue_access_'.$issue->id;
    $response = $this->post($base.'/login', ['password' => 'invitation-password'])->assertSessionHasNoErrors();
    $this->withUnencryptedCookie($name, $response->getCookie($name, false)->getValue());
    session()->flush();
    $this->travel(7 * 24 * 60 * 60 - 1)->seconds();
    $this->get($base)->assertOk()->assertCookieMissing($name);
    $this->travel(1)->seconds();
    $this->get($base)->assertRedirect($base.'/login')->assertCookieExpired($name);
});

test('reader cookies reject tampering and cannot authorize another issue', function () {
    $issue = Issue::factory()->published()->create(['password' => 'invitation-password']);
    $other = Issue::factory()->published()->create(['password' => 'invitation-password']);
    $base = '/issues/'.$issue->slug;
    $name = 'issue_access_'.$issue->id;
    $response = $this->post($base.'/login', ['password' => 'invitation-password']);
    $cookie = $response->getCookie($name, false)->getValue();
    session()->flush();
    $this->withUnencryptedCookie($name, $cookie);
    $this->get($base)->assertOk();
    $this->withUnencryptedCookie('issue_access_'.$other->id, $cookie);
    $this->get('/issues/'.$other->slug)->assertRedirect('/issues/'.$other->slug.'/login');
    $this->withUnencryptedCookie($name, substr_replace($cookie, '!', 10, 1));
    $this->get($base)->assertRedirect($base.'/login');
});

test('legacy session authorizations keep their original deadline without gaining a reader cookie', function () {
    $this->freezeTime();
    $issue = Issue::factory()->published()->create(['password' => 'invitation-password']);
    $base = '/issues/'.$issue->slug;
    $this->withSession(['issue_access.'.$issue->id => [
        'expires_at' => now()->addDay()->getTimestamp(),
        'password_hash' => hash('sha256', $issue->password),
    ]]);
    $this->get($base)->assertOk()->assertCookieMissing('issue_access_'.$issue->id);
    $this->travel(24)->hours();
    $this->get($base)->assertRedirect($base.'/login');
});

test('changing or removing the password and unpublishing revoke existing access', function (string $change) {
    $issue = Issue::factory()->published()->create(['password' => 'invitation-password']);
    $base = '/issues/'.$issue->slug;
    $response = $this->post($base.'/login', ['password' => 'invitation-password']);
    $name = 'issue_access_'.$issue->id;
    $this->withUnencryptedCookie($name, $response->getCookie($name, false)->getValue());
    session()->flush();
    $this->get($base)->assertOk();

    if ($change === 'replace') {
        $issue->update(['password' => 'replacement-password']);
        $this->get($base)->assertRedirect($base.'/login')->assertCookieExpired($name);
        $this->post($base.'/login', ['password' => 'invitation-password'])->assertSessionHasErrors('password');
        $response = $this->post($base.'/login', ['password' => 'replacement-password'])->assertSessionHasNoErrors();
        $this->withUnencryptedCookie($name, $response->getCookie($name, false)->getValue());
        $this->get($base)->assertOk();
    } elseif ($change === 'remove') {
        $issue->update(['password' => null]);
        $this->get($base)->assertForbidden();
        $this->get($base.'/login')->assertForbidden();
        $this->post($base.'/login', ['password' => 'invitation-password'])->assertForbidden();
    } else {
        $issue->update(['is_published' => false]);
        $this->get($base)->assertNotFound();
    }
})->with(['replace', 'remove', 'unpublish']);

test('private photographs require current authorization and belong to the requested issue', function () {
    config(['filesystems.default' => 'private', 'filesystems.disks.s3.region' => null]);
    Storage::fake('private');
    $issue = Issue::factory()->published()->create([
        'password' => 'invitation-password', 'cover_photo_path' => 'issues/cover.jpg',
    ]);
    $event = Event::factory()->create(['photos' => [
        ['path' => 'events/first.jpg', 'alt' => 'First'],
        ['path' => 'events/second.jpg', 'alt' => 'Second'],
    ]]);
    $unrelated = Event::factory()->create();
    $issue->events()->attach($event);
    Storage::disk()->put('issues/cover.jpg', 'cover bytes');
    Storage::disk()->put('events/first.jpg', 'first photo bytes');
    Storage::disk()->put('events/second.jpg', 'second photo bytes');
    $base = '/issues/'.$issue->slug;
    $photo = $base.'/events/'.$event->id.'/photos/1';

    $response = $this->post($base.'/login', ['password' => 'invitation-password']);
    $name = 'issue_access_'.$issue->id;
    $this->withUnencryptedCookie($name, $response->getCookie($name, false)->getValue());
    session()->flush();
    $this->travel(3)->days();
    $this->get($base.'/cover')->assertOk()->assertStreamedContent('cover bytes')
        ->assertHeader('Cache-Control', 'no-store, private');
    $this->get($photo)->assertOk()->assertStreamedContent('second photo bytes')
        ->assertHeader('Cache-Control', 'no-store, private');
    $this->get($base.'/events/'.$event->id.'/photos/2')->assertNotFound();
    $this->get($base.'/events/'.$unrelated->id.'/photos/0')->assertNotFound();
    $this->travel(4)->days();
    $this->get($photo)->assertRedirect($base.'/login');
    $this->get($base.'/cover')->assertRedirect($base.'/login');
});

test('admin sessions cannot bypass the reader gate but can preview passwordless drafts', function () {
    $issue = Issue::factory()->published()->create();
    $this->actingAs(User::factory()->admin()->create());
    $this->get('/issues/'.$issue->slug)->assertForbidden();
    $issue->update(['is_published' => false]);
    $this->get('/issues/'.$issue->slug.'/preview')->assertOk();
});

test('the Christmas card preserves the original file and requires current issue access for viewing and downloading', function () {
    $issue = Issue::factory()->published()->create(['name' => '2026', 'password' => 'invitation-password']);
    $other = Issue::factory()->published()->create(['name' => '2027', 'password' => 'other-password']);
    $base = '/issues/'.$issue->slug;
    $path = resource_path('images/christmas-cards/2026.jpg');

    $this->post($base.'/login', ['password' => 'invitation-password']);
    $this->get($base)->assertInertia(fn (Assert $page) => $page
        ->where('issue.christmas_card', url($base.'/card')));

    foreach (['/card', '/card?download=1'] as $suffix) {
        $response = $this->get($base.$suffix)->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('Cache-Control', 'no-store, private');
        expect($response->baseResponse->getFile()->getPathname())->toBe($path);
    }
    $this->get($base.'/card?download=1')->assertDownload('six-family-christmas-card-2026.jpg');

    $this->get('/issues/'.$other->slug.'/card')->assertRedirect('/issues/'.$other->slug.'/login');
    $this->post('/issues/'.$other->slug.'/login', ['password' => 'other-password']);
    $this->get('/issues/'.$other->slug)->assertInertia(fn (Assert $page) => $page
        ->where('issue.christmas_card', null));
    $this->get('/issues/'.$other->slug.'/card')->assertNotFound();

    $this->travel(7)->days();
    $this->get($base.'/card')->assertRedirect($base.'/login');
    $this->get($base.'/card?download=1')->assertRedirect($base.'/login');
});

test('only editors can view or download the Christmas card in a draft preview', function () {
    $issue = Issue::factory()->create(['name' => '2026']);
    $base = '/issues/'.$issue->slug.'/preview';
    $this->get($base.'/card')->assertRedirect('/admin/login');
    $this->actingAs(User::factory()->create());
    $this->get($base.'/card?download=1')->assertForbidden();
    $this->actingAs(User::factory()->admin()->create());
    $this->get($base)->assertInertia(fn (Assert $page) => $page
        ->where('issue.christmas_card', url($base.'/card')));
    $this->get($base.'/card')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    $this->get($base.'/card?download=1')->assertDownload('six-family-christmas-card-2026.jpg');
    $this->get('/issues/'.$issue->slug.'/card')->assertNotFound();
});

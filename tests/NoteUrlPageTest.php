<?php

declare(strict_types=1);

namespace Notebook\Tests;

/** GET /notes/{uuid}/ serves the app page (docs/issues/note-url-and-page-title.md). */
final class NoteUrlPageTest extends ApiTestCase
{
    private function page(string $path, ?string $user = 'alice'): \Notebook\Response
    {
        $cookies = $user === null ? [] : ['session' => $this->cookieOf($user)];
        return $this->app->handle($this->buildRequest('GET', $path, [], '', $cookies));
    }

    public function testLoggedInGetsAppPageForNoteUrl(): void
    {
        $note = $this->insertNote('Mine', null, $this->aliceId, 'body');
        $response = $this->page("/notes/$note/");

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame('text/html; charset=utf-8', $response->header('Content-Type'));
        $this->assertSame('no-store', $response->header('Cache-Control'));
        $this->assertStringContainsString('data-user-id="' . $this->aliceId . '"', $response->body());
    }

    public function testNoteUrlReturnsSameHtmlAsRoot(): void
    {
        $note = $this->insertNote('Mine', null, $this->aliceId);

        $this->assertSame($this->page('/')->body(), $this->page("/notes/$note/")->body());
    }

    public function testMissingNoteIdStillGetsAppPage(): void
    {
        $response = $this->page('/notes/' . $this->uuid4() . '/');

        $this->assertSame(200, $response->status());
        $this->assertStringContainsString('data-user-id="' . $this->aliceId . '"', $response->body());
    }

    public function testForeignNoteIdStillGetsAppPage(): void
    {
        $bobNote = $this->insertNote('Bobs', null, $this->bobId);

        $response = $this->page("/notes/$bobNote/");

        $this->assertSame(200, $response->status());
        $this->assertStringNotContainsString('Bobs', $response->body());
    }

    public function testAnonymousIsRedirectedToLoginWithNext(): void
    {
        $note = $this->uuid4();
        $response = $this->page("/notes/$note/", null);

        $this->assertSame(302, $response->status());
        $this->assertSame("/accounts/login/?next=/notes/$note/", $response->header('Location'));
    }

    public function testAnonymousWithSessionButNoUserIsRedirectedToLoginWithNext(): void
    {
        [$cookie] = $this->app->sessions()->create(null);
        $note = $this->uuid4();

        $response = $this->app->handle($this->buildRequest('GET', "/notes/$note/", [], '', ['session' => $cookie]));

        $this->assertSame(302, $response->status());
        $this->assertSame("/accounts/login/?next=/notes/$note/", $response->header('Location'));
    }

    public function testLoginWithNextReturnsToNoteUrl(): void
    {
        $note = $this->uuid4();
        $response = $this->attemptLogin($this->app, null, 'alice', self::PASSWORD, "/notes/$note/");

        $this->assertSame(302, $response->status());
        $this->assertSame("/notes/$note/", $response->header('Location'));
    }

    public function testNonUuidPathIsPlain404(): void
    {
        $response = $this->page('/notes/not-a-uuid/');

        $this->assertSame(404, $response->status());
        $this->assertSame('Not found', $response->body());
    }

    public function testPostOnNoteUrlIsJson405(): void
    {
        $note = $this->insertNote('Mine', null, $this->aliceId);
        $response = $this->api('POST', "/notes/$note/", []);

        $this->assertSame(405, $response->status(), $response->body());
        $this->assertSame(['error' => 'method not allowed'], $response->decoded());
        $this->assertSame('GET', $response->header('Allow'));
    }

    public function testPostOnNoteUrlWithoutCsrfIsForbiddenBeforeMethodCheck(): void
    {
        $note = $this->insertNote('Mine', null, $this->aliceId);
        $response = $this->rawApi('POST', "/notes/$note/", '{}', 'alice', null);

        $this->assertSame(403, $response->status(), $response->body());
    }

    public function testAnonymousPostOnNoteUrlIsUnauthorizedBeforeMethodCheck(): void
    {
        $note = $this->uuid4();
        $response = $this->api('POST', "/notes/$note/", [], null);

        $this->assertSame(401, $response->status(), $response->body());
    }
}

<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\PageController;
use Notebook\Request;
use Notebook\Sessions;
use Notebook\UserRepository;

final class PageControllerTest extends DatabaseTestCase
{
    private PageController $controller;
    private Sessions $sessions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sessions = new Sessions($this->pdo);
        $this->controller = new PageController($this->sessions, new UserRepository($this->pdo));
    }

    public function testWithoutSessionRedirectsToLogin(): void
    {
        $response = $this->controller->index(new Request('GET', '/'));

        $this->assertSame(302, $response->status());
        $this->assertSame('/accounts/login/?next=/', $response->header('Location'));
    }

    public function testAnonymousSessionRedirectsToLogin(): void
    {
        [$cookie] = $this->sessions->create(null);

        $response = $this->controller->index(new Request('GET', '/', [], '', [], ['session' => $cookie]));

        $this->assertSame(302, $response->status());
        $this->assertSame('/accounts/login/?next=/', $response->header('Location'));
    }

    public function testLoggedInRendersNotebookPageWithUsernameAndUserId(): void
    {
        $alice = (new UserRepository($this->pdo))->create('alice', 'secret-pass');
        [$cookie] = $this->sessions->create($alice['id']);

        $response = $this->controller->index(new Request('GET', '/', [], '', [], ['session' => $cookie]));

        $this->assertSame(200, $response->status());
        $this->assertSame('text/html; charset=utf-8', $response->header('Content-Type'));
        $this->assertSame('no-store', $response->header('Cache-Control'));
        $this->assertStringContainsString('alice', $response->body());
        $this->assertStringContainsString('data-user-id="' . $alice['id'] . '"', $response->body());
    }
}

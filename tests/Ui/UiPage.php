<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

use Playwright\Exception\TimeoutException;
use Playwright\Input\KeyboardInterface;
use Playwright\Input\MouseInterface;
use Playwright\Locator\LocatorInterface;
use Playwright\Page\PageInterface;

/**
 * Thin wrapper over a Playwright page with the shortcuts the tests use.
 *
 * waitForFunction() polls page.evaluate(): Playwright's own waitForFunction evaluates a string
 * predicate with eval inside the page, which the app's Content Security Policy
 * (script-src 'self', no 'unsafe-eval') blocks. evaluate() is not affected.
 */
final class UiPage
{
    public function __construct(public readonly PageInterface $page)
    {
    }

    public function goto(string $url): void
    {
        $this->page->goto($url);
    }

    public function url(): string
    {
        return $this->page->url();
    }

    public function locator(string $selector): LocatorInterface
    {
        return $this->page->locator($selector);
    }

    public function click(string $selector): void
    {
        $this->page->locator($selector)->click();
    }

    public function fill(string $selector, string $value): void
    {
        $this->page->locator($selector)->fill($value);
    }

    public function inputValue(string $selector): string
    {
        return $this->page->locator($selector)->inputValue();
    }

    /** @param array<string, mixed> $options */
    public function waitForSelector(string $selector, array $options = []): void
    {
        $this->page->waitForSelector($selector, $options);
    }

    public function waitForURL(string $pattern): void
    {
        $this->page->waitForURL($pattern);
    }

    /** Only for asserting that nothing happens; wait for an observable condition otherwise. */
    public function waitForTimeout(int $ms): void
    {
        usleep($ms * 1000);
    }

    /** Resolves after two animation frames, so layout and handlers of a preceding input have run. */
    public function settle(): void
    {
        $this->page->evaluate('() => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(() => resolve(true))))');
    }

    /** @param array<string, mixed> $options */
    public function reload(array $options = []): void
    {
        $this->page->reload($options);
    }

    /** Arrow function or expression; $arg is passed to arrow functions. */
    public function evaluate(string $expression, mixed $arg = null): mixed
    {
        return $this->page->evaluate($expression, $arg);
    }

    /**
     * Waits until the JS expression is truthy. With $arg, $expression must be an arrow function
     * taking that argument, e.g. 'key => localStorage.getItem(key) === null'.
     */
    public function waitForFunction(string $expression, mixed $arg = null, int $timeout = 10000): void
    {
        $deadline = microtime(true) + $timeout / 1000;
        $script = $arg === null ? '() => !!(' . $expression . ')' : '(arg) => !!((' . $expression . ')(arg))';
        while (true) {
            $result = $arg === null ? $this->page->evaluate($script) : $this->page->evaluate($script, $arg);
            if ($result) {
                return;
            }
            if (microtime(true) >= $deadline) {
                throw new TimeoutException(sprintf('waitForFunction timed out after %d ms: %s', $timeout, $expression));
            }
            usleep(50000);
        }
    }

    public function mouse(): MouseInterface
    {
        return $this->page->mouse();
    }

    public function keyboard(): KeyboardInterface
    {
        return $this->page->keyboard();
    }

    /** @return list<string> */
    public function pageErrors(): array
    {
        return array_map(
            static fn ($e) => $e->message(),
            $this->page->pageErrors(['filter' => 'all']),
        );
    }
}

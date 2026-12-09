<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

use Notebook\Sessions;
use PHPUnit\Framework\TestCase;
use Playwright\Browser\BrowserContextInterface;
use Playwright\Browser\BrowserInterface;
use Playwright\Locator\LocatorInterface;
use Playwright\PlaywrightClient;
use Playwright\PlaywrightFactory;

/**
 * Base class of the Playwright UI tests.
 *
 * Starts one `php -S` server (public/router.php) and one browser per test class, against the MySQL
 * test database. Before each test it empties the tables, creates the user alice (password "pw") and
 * opens a fresh browser context with one page.
 *
 * Dialogs are recorded in $dialogs as [type, message]. confirm() is accepted unless $dialogAccept is
 * false, prompt() is dismissed (folder names are typed inline in the tree), beforeunload is always accepted.
 */
abstract class UiTestCase extends TestCase
{
    /** Debounce of the autosave and view-state saves; used only where no observable signal exists. */
    protected const DEBOUNCE_MS = 300;

    protected static string $browserName = 'chromium';

    protected static PhpServer $server;
    protected static string $baseUrl;

    private static ?PlaywrightClient $client = null;
    private static ?BrowserInterface $browser = null;

    /** One browser per engine and one php -S server for the whole run; every test gets its own context. */
    private static array $browsers = [];
    private static bool $shutdownRegistered = false;

    protected User $user;
    protected BrowserContextInterface $context;
    protected UiPage $page;

    /** @var list<array{0: string, 1: string}> */
    protected array $dialogs = [];
    protected bool $dialogAccept = true;

    /** Records client-side downloads (the library has no download API): see downloadText() in DownloadUiTest. */
    private const DOWNLOAD_SHIM = <<<'JS'
    (() => {
      window.__downloads = [];
      const blobs = new Map();
      const createObjectURL = URL.createObjectURL.bind(URL);
      URL.createObjectURL = (blob) => {
        const url = createObjectURL(blob);
        blobs.set(url, blob);
        return url;
      };
      const click = HTMLAnchorElement.prototype.click;
      HTMLAnchorElement.prototype.click = function () {
        if (this.download) {
          const name = this.download;
          const blob = blobs.get(this.href);
          blob.text().then((text) => window.__downloads.push({ name, text }));
          return;
        }
        return click.call(this);
      };
    })();
    JS;

    /** Waits until the page has opened a dialog of the given type (confirm() is recorded asynchronously). */
    protected function waitForDialog(string $type = 'confirm', int $timeoutMs = 5000): void
    {
        $deadline = microtime(true) + $timeoutMs / 1000;
        while (!in_array($type, array_column($this->dialogs, 0), true)) {
            if (microtime(true) >= $deadline) {
                $this->fail("no $type dialog within $timeoutMs ms");
            }
            $this->page->evaluate('() => 1');
        }
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        Db::pdo();
        if (!isset(self::$server)) {
            self::$server = new PhpServer();
            self::$server->start();
            self::$baseUrl = self::$server->url;
        }
        if (!self::$shutdownRegistered) {
            self::$shutdownRegistered = true;
            register_shutdown_function(static function (): void {
                foreach (self::$browsers as $browser) {
                    try {
                        $browser->close();
                    } catch (\Throwable) {
                    }
                }
                self::$server->stop();
            });
        }
        self::$client ??= PlaywrightFactory::create();
        $engine = static::$browserName;
        self::$browsers[$engine] ??= ($engine === 'firefox' ? self::$client->firefox() : self::$client->chromium())->withHeadless(true)->launch();
        self::$browser = self::$browsers[$engine];
    }

    protected function setUp(): void
    {
        parent::setUp();
        Db::truncateAll();
        $this->user = User::create('alice', 'pw');
        $this->dialogs = [];
        $this->dialogAccept = true;

        $this->context = self::$browser->newContext();
        $this->context->addInitScript(self::DOWNLOAD_SHIM);
        $raw = $this->context->newPage();
        $raw->setDefaultTimeout(10000);
        $raw->events()->onDialog(function ($dialog): void {
            $this->dialogs[] = [$dialog->type(), $dialog->message()];
            if ($dialog->type() === 'prompt') {
                $dialog->dismiss();
            } elseif ($this->dialogAccept || $dialog->type() === 'beforeunload') {
                $dialog->accept();
            } else {
                $dialog->dismiss();
            }
        });
        $this->page = new UiPage($raw);
    }

    protected function tearDown(): void
    {
        try {
            $this->context->close();
        } catch (\Throwable) {
        }
        parent::tearDown();
    }

    /** Cmd on macOS, Ctrl elsewhere. */
    protected static function mod(): string
    {
        return PHP_OS_FAMILY === 'Darwin' ? 'Meta' : 'Control';
    }

    protected function login(string $username = 'alice', string $password = 'pw'): void
    {
        $this->page->goto(self::$baseUrl . '/accounts/login/');
        $this->page->fill('#id_username', $username);
        $this->page->fill('#id_password', $password);
        $this->page->click('button[type=submit]');
    }

    /** Opens the app as the fixture user through a session cookie, skipping the login form (and its password check). */
    protected function openApp(): void
    {
        [$cookie] = (new Sessions(Db::pdo()))->create($this->user->id);
        $this->context->addCookies([['name' => Sessions::COOKIE, 'value' => $cookie, 'url' => self::$baseUrl]]);
        $this->page->goto(self::$baseUrl . '/');
        // #tree exists before the JS fetches the notes, so wait for the rendered tree:
        // either a row or the "No notes yet." hint.
        $this->page->waitForSelector('#tree .row, #tree .empty-tree', ['state' => 'attached']);
    }

    /**
     * Creates a document from the "+" create menu (#btn-new): opens the menu, then chooses the item.
     * $type is one of note, drawing, feed, folder (the item ids are #btn-new-$type).
     */
    protected function clickCreate(string $type): void
    {
        if (!in_array($type, ['note', 'drawing', 'feed', 'folder'], true)) {
            throw new \InvalidArgumentException("unknown create type $type");
        }
        $this->page->click('#btn-new');
        $this->page->click('#btn-new-' . $type);
    }

    /** Types a folder name into the inline input of the tree row (New folder or Rename) and presses Enter. */
    protected function typeFolderName(string $name): void
    {
        $input = $this->page->locator('#tree .row input');
        $input->waitFor();
        $input->fill($name);
        $this->page->keyboard()->press('Enter');
    }

    /** New folder from the create menu, then the name typed inline; waits until the folder row is rendered. */
    protected function createFolderInline(string $name): void
    {
        $this->clickCreate('folder');
        $this->typeFolderName($name);
        $this->row($name)->waitFor();
    }

    protected function row(string $text): LocatorInterface
    {
        return $this->page->locator('#tree .row')->filter(['hasText' => $text]);
    }

    protected function bodyText(): string
    {
        return $this->page->evaluate(
            "() => [...document.querySelectorAll('#body .cm-line')].map(l => l.textContent).join('\\n')"
        );
    }

    protected function statusText(): string
    {
        return $this->page->locator('#status')->innerText();
    }

    /** @return list<string> */
    protected function draftKeys(): array
    {
        return $this->page->evaluate(
            "() => Object.keys(localStorage).filter(k => k.includes(':draft:'))"
        );
    }

    protected function waitForDraft(): void
    {
        $this->page->waitForFunction('Object.keys(localStorage).some(k => k.includes(":draft:"))');
    }

    protected function isSelected(string $text): bool
    {
        return $this->hasClass($this->row($text), 'selected');
    }

    protected function hasClass(LocatorInterface $locator, string $class): bool
    {
        return in_array($class, preg_split('/\s+/', trim((string) $locator->getAttribute('class'))), true);
    }

    /** @return list<string> */
    protected function dialogTypes(): array
    {
        return array_column($this->dialogs, 0);
    }

    protected function lastDialogMessage(): string
    {
        return $this->dialogs[array_key_last($this->dialogs)][1];
    }

    /** @param array{x: float, y: float, width: float, height: float}|null $box */
    protected function center(?array $box): array
    {
        return [$box['x'] + $box['width'] / 2, $box['y'] + $box['height'] / 2];
    }
}

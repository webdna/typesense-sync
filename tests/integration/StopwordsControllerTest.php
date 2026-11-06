<?php

namespace webdna\typesensesync\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\events\RegisterUrlRulesEvent;
use craft\helpers\Db;
use craft\web\Request;
use craft\web\TemplateResponseBehavior;
use craft\web\UrlManager;
use craft\web\UrlRule;
use craft\web\View;
use Throwable;
use Typesense\Client as TypesenseClient;
use webdna\typesensesync\controllers\StopwordsController;
use webdna\typesensesync\models\Settings;
use webdna\typesensesync\models\StopwordSet;
use webdna\typesensesync\records\StopwordPickRecord;
use webdna\typesensesync\services\Stopwords;
use webdna\typesensesync\tests\Support\TestCollections;
use webdna\typesensesync\TypesenseSync;
use yii\base\Event;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * The Stopwords screen through Craft's real controller dispatch (insights spec 1.1, task 1.9): its
 * address (BR-26), who may open it (BR-20, TS-7 step 2), sets saved and refused through the form
 * (BR-1, BR-2, TS-2, TN-15), an unreachable server (TS-3), the empty states (TS-8 step 4), delete
 * refused for a picked set and an edited `common_en` left alone (BR-4, BR-5, TS-11 steps 2-3), and
 * sets made elsewhere (TN-22, TN-24).
 *
 * The suite's server is its own, so a test may delete every set; `TestCollections::deleteAll()`
 * deletes the prefixed ones and puts `common_en` back as shipped.
 */
class StopwordsControllerTest extends Unit
{
    /**
     * Every POST action, by route.
     */
    private const ACTIONS = ['stopwords/save', 'stopwords/delete', 'stopwords/save-picks'];

    private TypesenseSync $plugin;

    private TypesenseClient $admin;

    private string $prefix;

    private CmsEdition $edition;

    private string $controllerNamespace;

    protected function _before(): void
    {
        $this->plugin = TypesenseSync::getInstance();
        $this->prefix = 'it' . bin2hex(random_bytes(4)) . '_';
        // As in RulesControllerTest: the CLI makes the plugin pick its console controllers.
        $this->controllerNamespace = $this->plugin->controllerNamespace;
        $this->plugin->controllerNamespace = 'webdna\typesensesync\controllers';
        // Solo lets every user do everything; permissions only mean something on Pro.
        $this->edition = Craft::$app->edition;
        Craft::$app->edition = CmsEdition::Pro;
        Craft::$app->getProjectConfig()->writeYamlAutomatically = false;
        Db::delete(StopwordPickRecord::TABLE);
        $this->useSettings($this->settings());
        $this->admin = $this->plugin->client->createClient($this->settings(), 0);
    }

    protected function _after(): void
    {
        Db::delete(StopwordPickRecord::TABLE);
        TestCollections::deleteAll($this->admin, $this->prefix);
        Craft::$app->getUrlManager()->setRouteParams([], false);
        $this->plugin->targets->setSettings(null);
        $this->plugin->client->setClient(null);
        Craft::$app->getUser()->setIdentity(null);
        Craft::$app->edition = $this->edition;
        $this->plugin->controllerNamespace = $this->controllerNamespace;
        Craft::$app->getRequest()->setIsCpRequest(null);
        $_SERVER['REQUEST_METHOD'] = 'GET';
    }

    // BR-26 ------------------------------------------------------------------------------------------

    public function testTheScreenKeepsItsAddressAheadOfTheCollectionRule(): void
    {
        $event = new RegisterUrlRulesEvent(['rules' => []]);
        Event::trigger(UrlManager::class, UrlManager::EVENT_REGISTER_CP_URL_RULES, $event);
        $urlManager = Craft::$app->getUrlManager();
        $resolve = function(string $path) use ($event, $urlManager): mixed {
            foreach ($event->rules as $pattern => $route) {
                $result = (new UrlRule(['pattern' => $pattern, 'route' => $route]))->parseRequest($urlManager, new Request(['pathInfo' => $path]));

                if ($result !== false) {
                    return $result;
                }
            }

            return null;
        };

        $this->assertSame(['typesense-sync/stopwords/index', []], $resolve('typesense/stopwords'), 'never the collection rule');
        $this->assertSame(['typesense-sync/stopwords/edit', []], $resolve('typesense/stopwords/new'));
        $this->assertSame(['typesense-sync/stopwords/edit', ['name' => 'common_en']], $resolve('typesense/stopwords/edit/common_en'));
        // Yii decodes the path before the rules see it (Request::resolvePathInfo()).
        $this->assertSame(['typesense-sync/stopwords/edit', ['name' => 'odd name']], $resolve('typesense/stopwords/edit/odd name'), 'a name made elsewhere arrives whole');
        $this->assertSame(['typesense-sync/rules/collection', ['collection' => 'content']], $resolve('typesense/content'));

        // The edit link carries the name back whole, whether Craft writes the path as a path or as `?p=`.
        $general = Craft::$app->getConfig()->getGeneral();
        $omit = $general->omitScriptNameInUrls;

        try {
            foreach ([true, false] as $general->omitScriptNameInUrls) {
                $url = StopwordsController::editUrl('odd name');
                parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
                $path = $general->omitScriptNameInUrls ? rawurldecode((string)parse_url($url, PHP_URL_PATH)) : (string)($query['p'] ?? '');
                $this->assertStringEndsWith('typesense/stopwords/edit/odd name', $path, $url);
            }
        } finally {
            $general->omitScriptNameInUrls = $omit;
        }
    }

    // BR-20 ------------------------------------------------------------------------------------------

    public function testOnlyAManagerOfRulesOpensTheScreenOrSeesItsLink(): void
    {
        // TS-7 step 2.
        $set = $this->savedSet('kept');
        Db::insert(StopwordPickRecord::TABLE, ['collection' => 'content', 'stopwordSet' => $set]);
        $viewer = $this->user(['accessCp', TypesenseSync::PERMISSION_INSIGHTS]);
        $nobody = $this->user(['accessCp']);
        $manager = $this->user(['accessCp', TypesenseSync::PERMISSION_RULES]);

        Craft::$app->getUser()->setIdentity($viewer);
        $this->assertArrayNotHasKey('subnav', (array)$this->plugin->sectionNavItem(), 'a viewer sees no Stopwords link');
        Craft::$app->getUser()->setIdentity($manager);
        $this->assertSame([
            'collections' => ['label' => 'Collections', 'url' => 'typesense'],
            'stopwords' => ['label' => 'Stopwords', 'url' => 'typesense/stopwords'],
        ], $this->plugin->sectionNavItem()['subnav'] ?? null);

        foreach ([$viewer, $nobody] as $user) {
            foreach ([['stopwords/index', []], ['stopwords/edit', []], ['stopwords/edit', ['name' => $set]]] as [$route, $params]) {
                $this->assertRefused(ForbiddenHttpException::class, $route, $params, $user, ['method' => 'GET']);
            }

            foreach (self::ACTIONS as $action) {
                $this->assertRefused(ForbiddenHttpException::class, $action, $this->validBody($action, $set), $user);
            }
        }

        $this->assertSame(['the'], $this->plugin->stopwords->getSet($set)?->words, 'nothing changed or deleted');
        $this->assertSame($set, $this->plugin->stopwords->getPick('content'), 'pick kept');

        foreach ([['stopwords/index', []], ['stopwords/edit', []], ['stopwords/edit', ['name' => $set]]] as [$route, $params]) {
            $this->assertSame(200, $this->dispatch($route, $params, $manager, ['method' => 'GET'])->getStatusCode(), $route);
        }

        $this->assertRefused(NotFoundHttpException::class, 'stopwords/edit', ['name' => $this->prefix . 'nope'], $manager, ['method' => 'GET']);
        $this->assertRefused(NotFoundHttpException::class, 'stopwords/reorder', ['ids' => '[]'], $manager);
        $this->assertRefused(NotFoundHttpException::class, 'stopwords/toggle', ['id' => $set], $manager);
    }

    // BR-1, BR-2 -------------------------------------------------------------------------------------

    public function testAPhraseIsRefusedWithEveryReasonAndNothingReachesTheServer(): void
    {
        // TS-2 step 1, AC-2. The textarea arrives as one string, split here (profile Trap).
        $user = $this->manager();
        $name = $this->prefix . 'care';

        $response = $this->dispatch('stopwords/save', ['name' => $name, 'locale' => 'en', 'words' => "care home\ncare-home\n  The \nthe"], $user);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(['“care home”: One word per entry.', '“care-home”: One word per entry.'], $response->data['errors']['words'] ?? null);
        $this->assertArrayNotHasKey('nameTaken', (array)$response->data['set'], 'the injected check stays out of the response');
        $this->assertNull($this->plugin->stopwords->getSet($name), 'nothing sent');
    }

    public function testASavedSetIsLiveAtOnceAndReadsBackAsTheServerKeepsIt(): void
    {
        // TS-2 step 2, journey 3a: a new set from the textarea, then its form shows the server's words.
        $user = $this->manager();
        $name = $this->prefix . 'care_words';

        $response = $this->dispatch('stopwords/save', ['name' => $name, 'locale' => 'en', 'words' => "  The \r\nthe\n\ncafé\ncafe\nnear"], $user);

        $this->assertSame(200, $response->getStatusCode(), json_encode($response->data) ?: '');
        $this->assertSame("Stopword set $name saved. It is live wherever it is picked.", $response->data['message']);
        $this->assertEqualsCanonicalizing(['cafe', 'near', 'the'], $this->plugin->stopwords->getSet($name)?->words, 'blank lines dropped, repeats and folds collapsed');
        $this->assertSame('en', $this->plugin->stopwords->getSet($name)->locale);

        // The server keeps its own order; the form lists them alphabetically.
        $html = $this->render($this->dispatch('stopwords/edit', ['name' => $name], $user, ['method' => 'GET']));
        $this->assertStringContainsString("cafe\nnear\nthe</textarea>", $html);
        $this->assertStringContainsString('3 of 1000 words.', $html);
        $this->assertStringNotContainsString('name="name"', $html, 'a set’s name cannot be changed');
        $this->assertStringContainsString('name="existing" value="' . $name . '"', $html);
    }

    public function testCountNameAndTakenNameAreRefused(): void
    {
        // TS-2 steps 3-4, TN-15's create half.
        $user = $this->manager();
        $name = $this->prefix . 'many';
        $words = implode("\n", array_map(fn(int $i) => 'w' . $i, range(1, 1001)));

        $response = $this->dispatch('stopwords/save', ['name' => $name, 'words' => $words], $user);
        $this->assertSame(['A set can have at most 1000 words.'], $response->data['errors']['words'] ?? null);
        $response = $this->dispatch('stopwords/save', ['name' => $name, 'words' => " \n "], $user);
        $this->assertSame(['A set needs at least one word.'], $response->data['errors']['words'] ?? null);
        $this->assertNull($this->plugin->stopwords->getSet($name));

        $response = $this->dispatch('stopwords/save', ['name' => 'care words', 'words' => 'the'], $user);
        $this->assertSame(['A set’s name can use only letters, numbers, underscores and hyphens.'], $response->data['errors']['name'] ?? null);
        $response = $this->dispatch('stopwords/save', ['name' => Stopwords::COMMON_EN, 'words' => 'the'], $user);
        $this->assertSame(['A set named common_en already exists.'], $response->data['errors']['name'] ?? null);
        $this->assertCount(54, $this->plugin->stopwords->getSet(Stopwords::COMMON_EN)->words ?? [], 'common_en untouched');
    }

    public function testARefusedPagePostComesBackWithWhatWasTypedEscaped(): void
    {
        // BR-1's "the form keeps what the editor typed", and BR-21 for the textarea.
        $user = $this->manager();
        $typed = "the\n</textarea><script>alert(1)</script>";

        $response = $this->dispatch('stopwords/save', ['name' => $this->prefix . 'x', 'locale' => 'en', 'words' => $typed], $user, ['json' => false], allowNull: true);
        $this->assertNull($response, 'a page post falls through to the form');
        $params = Craft::$app->getUrlManager()->getRouteParams();
        $this->assertSame($typed, $params['wordsText'] ?? null);
        $this->assertInstanceOf(StopwordSet::class, $params['set'] ?? null);

        $html = $this->render($this->dispatch('stopwords/edit', ['set' => $params['set'], 'wordsText' => $params['wordsText']], $user, ['method' => 'GET']));
        $this->assertStringNotContainsString('</textarea><script>', $html);
        $this->assertStringContainsString('&lt;/textarea&gt;&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringContainsString('value="' . $this->prefix . 'x"', $html, 'the name typed');
    }

    public function testAnEditReplacesTheWholeSetAndTheLaterSaveWins(): void
    {
        // TN-15: Typesense has no create-only call, so a second save of an existing set replaces it whole.
        $user = $this->manager();
        $name = $this->savedSet('shared');

        $this->dispatch('stopwords/save', ['existing' => $name, 'locale' => 'fr', 'words' => "école\ncafé"], $user);
        $this->dispatch('stopwords/save', ['existing' => $name, 'locale' => 'fr', 'words' => "école\nprès"], $user);

        $set = $this->plugin->stopwords->getSet($name);
        $this->assertEqualsCanonicalizing(['école', 'près'], $set?->words, 'accents kept outside en');
        $this->assertSame('fr', $set->locale);
    }

    // TN-22, TN-24 -----------------------------------------------------------------------------------

    public function testASetMadeElsewhereIsListedEditableAndShownAsTheServerHasItNow(): void
    {
        $user = $this->manager();
        $name = $this->prefix . 'Dashboard';
        $this->admin->stopwords->put(['name' => $name, 'stopwords' => ['near']]);

        $response = $this->dispatch('stopwords/index', [], $user, ['method' => 'GET']);
        $rows = array_column($this->variables($response)['tableData'], null, 'title');
        $this->assertSame(['id' => $name, 'title' => $name, 'url' => StopwordsController::editUrl($name), 'locale' => '', 'words' => 1, 'usedBy' => ''], $rows[$name] ?? null);
        $this->assertSame('', $rows[Stopwords::COMMON_EN]['usedBy'] ?? null);
        $this->assertStringContainsString('data-ts-notice="shared"', $this->render($response));

        // Changed in the dashboard: the screen reads the server's words at once.
        $this->admin->stopwords->put(['name' => $name, 'stopwords' => ['near', 'please']]);
        $html = $this->render($this->dispatch('stopwords/edit', ['name' => $name], $user, ['method' => 'GET']));
        $this->assertStringContainsString("near\nplease</textarea>", $html);

        $response = $this->dispatch('stopwords/save', ['existing' => $name, 'words' => "near\nplease\nme"], $user);
        $this->assertSame(200, $response->getStatusCode(), json_encode($response->data) ?: '');
        $this->assertEqualsCanonicalizing(['near', 'please', 'me'], $this->plugin->stopwords->getSet($name)?->words);
    }

    // BR-4, BR-5 -------------------------------------------------------------------------------------

    public function testAnEditToCommonEnStandsThroughTheNextApply(): void
    {
        // TS-11 step 2, journey 3.
        $user = $this->manager();
        $words = $this->plugin->stopwords->getSet(Stopwords::COMMON_EN)->words ?? [];
        $this->assertCount(54, $words);

        $this->dispatch('stopwords/save', ['existing' => Stopwords::COMMON_EN, 'locale' => 'en', 'words' => implode("\n", [...$words, 'please'])], $user);
        $this->assertFalse($this->plugin->stopwords->ensureShipped(), 'there, so not created');

        $set = $this->plugin->stopwords->getSet(Stopwords::COMMON_EN);
        $this->assertCount(55, $set->words ?? []);
        $this->assertContains('please', $set->words);
    }

    public function testDeletingASetACollectionPicksIsRefusedNamingIt(): void
    {
        // TS-11 step 3, journey 3a step 3, AC-12.
        $user = $this->manager();
        $picked = $this->savedSet('words');
        $loose = $this->savedSet('loose');
        $this->plugin->stopwords->savePicks(['content' => $picked]);

        $response = $this->dispatch('stopwords/delete', ['id' => $picked], $user);
        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame("$picked is used by content. Pick another set for it on the Stopwords screen first.", $response->data['message']);
        $this->assertNotNull($this->plugin->stopwords->getSet($picked), 'still there');

        $html = $this->render($this->dispatch('stopwords/edit', ['name' => $picked], $user, ['method' => 'GET']));
        $this->assertStringContainsString('Used by content. It cannot be deleted until another set is picked for it.', $html);

        // Two collections read "each", never "it".
        $this->plugin->stopwords->savePicks(['content' => $picked, 'other' => $picked]);
        $response = $this->dispatch('stopwords/delete', ['id' => $picked], $user);
        $this->assertSame("$picked is used by content, other. Pick another set for each on the Stopwords screen first.", $response->data['message']);
        $html = $this->render($this->dispatch('stopwords/edit', ['name' => $picked], $user, ['method' => 'GET']));
        $this->assertStringContainsString('Used by content, other. It cannot be deleted until another set is picked for each.', $html);
        $this->assertStringContainsString('for every site and environment using it', $html, 'the confirmation warns of other sites');

        $response = $this->dispatch('stopwords/delete', ['name' => $loose], $user);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertNull($this->plugin->stopwords->getSet($loose));
    }

    // BR-3 -------------------------------------------------------------------------------------------

    public function testPicksSaveNoneOrASetAndLeaveAMissingPickAsItIs(): void
    {
        $user = $this->manager();
        $set = $this->savedSet('care');
        $missing = $this->prefix . 'gone';
        Db::insert(StopwordPickRecord::TABLE, ['collection' => 'other', 'stopwordSet' => $missing]);

        $html = $this->render($this->dispatch('stopwords/index', [], $user, ['method' => 'GET']));
        $this->assertStringContainsString('data-ts-pick="other" data-ts-pick-state="missing"', $html);
        $this->assertStringContainsString("$missing (missing)", $html, 'offered as itself, so a save keeps it');
        $this->assertStringContainsString("The stopword set $missing is missing: every search on other fails", $html);

        // The page posts every select; the missing one unchanged.
        $response = $this->dispatch('stopwords/save-picks', ['picks' => ['content' => $set, 'other' => $missing]], $user);
        $this->assertSame(200, $response->getStatusCode(), json_encode($response->data) ?: '');
        $this->assertSame(['content' => $set, 'other' => $missing], $this->plugin->stopwords->getPicks());

        $response = $this->dispatch('stopwords/save-picks', ['picks' => ['content' => '', 'other' => $set]], $user);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['other' => $set], $this->plugin->stopwords->getPicks(), 'None deletes the row');

        $response = $this->dispatch('stopwords/save-picks', ['picks' => ['content' => $this->prefix . 'nope']], $user);
        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(['other' => $set], $this->plugin->stopwords->getPicks(), 'a set not on the server is never picked');
        $response = $this->dispatch('stopwords/save-picks', ['picks' => ['undeclared' => $set]], $user);
        $this->assertSame(400, $response->getStatusCode());
    }

    // TS-3 -------------------------------------------------------------------------------------------

    public function testAnUnreachableServerSavesNoSetShowsTheNoticeAndStillSavesPicks(): void
    {
        $user = $this->manager();
        $set = $this->savedSet('care');
        $this->useSettings($this->settings(['port' => '1', 'connectTimeout' => 1, 'timeout' => 1]));

        // Step 1.
        $response = $this->dispatch('stopwords/save', ['existing' => $set, 'words' => "near\nplease"], $user);
        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('Typesense could not be reached. Nothing was saved.', $response->data['message']);
        $response = $this->dispatch('stopwords/save', ['name' => $this->prefix . 'new', 'words' => 'near'], $user, ['json' => false], allowNull: true);
        $this->assertNull($response);
        $this->assertSame('near', Craft::$app->getUrlManager()->getRouteParams()['wordsText'] ?? null, 'what was typed is kept');

        // Step 2.
        $html = $this->render($this->dispatch('stopwords/index', [], $user, ['method' => 'GET']));
        $this->assertStringContainsString('data-ts-unreachable', $html);
        $this->assertStringNotContainsString('data-ts-stopword-sets', $html);
        $this->assertStringNotContainsString('data-ts-form="picks"', $html);

        // Step 3.
        $response = $this->dispatch('stopwords/save-picks', ['picks' => ['content' => $set]], $user);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Picks saved, but the sets could not be checked: Typesense could not be reached.', $response->data['message']);
        $this->assertSame($set, $this->plugin->stopwords->getPick('content'));

        $this->useSettings($this->settings());
        $this->assertSame(['the'], $this->plugin->stopwords->getSet($set)?->words, 'the set unchanged');
        $this->assertNull($this->plugin->stopwords->getSet($this->prefix . 'new'));
    }

    // TS-8 step 4 ------------------------------------------------------------------------------------

    public function testNoSetsThenNoPickEachSayWhatToDo(): void
    {
        $user = $this->manager();

        foreach ((array)($this->admin->stopwords->getAll()['stopwords'] ?? []) as $set) {
            $this->admin->stopwords->delete((string)$set['id']);
        }

        $html = $this->render($this->dispatch('stopwords/index', [], $user, ['method' => 'GET']));
        $this->assertStringContainsString('data-ts-empty="stopwords"', $html);
        $this->assertStringContainsString('“the garden room” finds the same as “garden room”', $html);
        $this->assertStringContainsString('one word per entry', $html);
        $this->assertStringContainsString('The plugin adds common_en, 54 common English words', $html);
        $this->assertStringContainsString('typesense/stopwords/new', $html);

        $this->savedSet('care');
        $html = $this->render($this->dispatch('stopwords/index', [], $user, ['method' => 'GET']));
        $this->assertStringNotContainsString('data-ts-empty', $html);
        $this->assertStringContainsString('data-ts-pick="content" data-ts-pick-state="none"', $html);
        $this->assertStringContainsString('data-ts-pick="other" data-ts-pick-state="none"', $html);
        $this->assertStringContainsString('ignores no words while it has none', $html);
    }

    // Helpers ----------------------------------------------------------------------------------------

    private function manager(): User
    {
        return $this->user(['accessCp', TypesenseSync::PERMISSION_RULES]);
    }

    private function savedSet(string $name): string
    {
        $name = $this->prefix . $name;
        $set = new StopwordSet(['name' => $name, 'words' => ['the']]);
        $this->assertTrue($this->plugin->stopwords->saveSet($set), implode(' ', $set->getFirstErrors()));

        return $name;
    }

    /**
     * @return array<string, mixed>
     */
    private function validBody(string $action, string $set): array
    {
        return match ($action) {
            'stopwords/save' => ['existing' => $set, 'words' => 'changed'],
            'stopwords/save-picks' => ['picks' => ['content' => '']],
            default => ['id' => $set],
        };
    }

    /**
     * @param class-string<Throwable> $expected
     * @param array<string, mixed> $params
     * @param array<string, mixed> $options
     */
    private function assertRefused(string $expected, string $route, array $params, ?User $user, array $options = []): void
    {
        try {
            $response = $this->dispatch($route, $params, $user, $options);
        } catch (Throwable $e) {
            $this->assertInstanceOf($expected, $e, sprintf('%s: %s', $route, $e->getMessage()));

            return;
        }

        $this->fail(sprintf('%s answered %d instead of refusing', $route, $response->getStatusCode()));
    }

    /**
     * Dispatch as Craft would a CP request (RulesControllerTest's recipe). A GET passes `$params` as
     * the URL rule's route params; a POST as the body. A refused page post answers null: Craft then
     * shows the form again with the route params.
     *
     * @param array<string, mixed> $params
     * @param array{cp?: bool, method?: string, csrf?: bool, json?: bool} $options
     */
    private function dispatch(string $route, array $params, ?User $user, array $options = [], bool $allowNull = false): ?Response
    {
        $request = Craft::$app->getRequest();
        $request->setQueryParams([]);
        Craft::$app->getUser()->setIdentity($user);
        $method = $options['method'] ?? 'POST';
        $_SERVER['REQUEST_METHOD'] = $method;
        $request->setIsCpRequest($options['cp'] ?? true);
        $accept = ($options['json'] ?? true) ? 'application/json' : 'text/html';
        $request->getHeaders()->set('Accept', $accept);
        $request->setAcceptableContentTypes([$accept => ['q' => 1]]);
        $request->enableCsrfValidation = true;
        $body = $method === 'POST' ? $params : [];

        if ($options['csrf'] ?? true) {
            $body[$request->csrfParam] = $request->getCsrfToken(true);
        }

        $request->setBodyParams($body);
        Craft::$app->getUrlManager()->setRouteParams([], false);
        Craft::$app->getResponse()->clear();
        Craft::$app->getResponse()->detachBehavior(TemplateResponseBehavior::NAME);
        $response = Craft::$app->runAction('typesense-sync/' . $route, $method === 'POST' ? [] : $params);

        if ($allowNull && $response === null) {
            return null;
        }

        $this->assertInstanceOf(Response::class, $response);

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    private function variables(Response $response): array
    {
        $behavior = $response->getBehavior(TemplateResponseBehavior::NAME);
        $this->assertInstanceOf(TemplateResponseBehavior::class, $behavior);

        return $behavior->variables;
    }

    /**
     * The screen a response would show, rendered as the CP renders it.
     */
    private function render(?Response $response): string
    {
        $behavior = $response?->getBehavior(TemplateResponseBehavior::NAME);
        $this->assertInstanceOf(TemplateResponseBehavior::class, $behavior);

        return Craft::$app->getView()->renderTemplate($behavior->template, $behavior->variables, View::TEMPLATE_MODE_CP);
    }

    /**
     * @param string[] $permissions
     */
    private function user(array $permissions): User
    {
        $name = 'u' . bin2hex(random_bytes(4));
        $user = new User(['username' => $name, 'email' => $name . '@example.test']);
        $this->assertTrue(Craft::$app->getElements()->saveElement($user, false), implode(' ', $user->getFirstErrors()));
        Craft::$app->getUserPermissions()->saveUserPermissions($user->id, $permissions);

        return $user;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function settings(array $values = []): Settings
    {
        return new Settings($values + [
            'host' => (string)getenv('TYPESENSE_TEST_HOST'),
            'port' => (string)getenv('TYPESENSE_TEST_PORT'),
            'protocol' => (string)getenv('TYPESENSE_TEST_PROTOCOL'),
            'apiKey' => (string)getenv('TYPESENSE_TEST_API_KEY'),
            'collectionPrefix' => $this->prefix,
            'collections' => ['content' => [], 'other' => []],
        ]);
    }

    private function useSettings(Settings $settings): void
    {
        $this->plugin->targets->setSettings($settings);
        $this->plugin->client->setClient($this->plugin->client->createClient($settings, 0));
    }
}

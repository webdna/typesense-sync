<?php

namespace webdna\typesensesync\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\db\ActiveRecord;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\events\RegisterCpNavItemsEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\helpers\Cp as CpHelper;
use craft\helpers\Db;
use craft\helpers\ElementHelper;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\models\Site;
use craft\services\UserPermissions;
use craft\web\Request;
use craft\web\TemplateResponseBehavior;
use craft\web\twig\variables\Cp;
use craft\web\UrlManager;
use craft\web\UrlRule;
use craft\web\View;
use DateTime;
use DateTimeZone;
use ReflectionProperty;
use Throwable;
use Typesense\Client as TypesenseClient;
use webdna\typesensesync\controllers\InsightsController;
use webdna\typesensesync\jobs\PushRules;
use webdna\typesensesync\jobs\UpdateInsights;
use webdna\typesensesync\models\Rule;
use webdna\typesensesync\models\Settings;
use webdna\typesensesync\models\Stopword;
use webdna\typesensesync\models\SynonymGroup;
use webdna\typesensesync\records\InsightsUpdateRecord;
use webdna\typesensesync\records\RuleRecord;
use webdna\typesensesync\records\SearchCountRecord;
use webdna\typesensesync\records\StopwordRecord;
use webdna\typesensesync\records\SynonymRecord;
use webdna\typesensesync\services\Insights;
use webdna\typesensesync\services\Rules;
use webdna\typesensesync\tests\fixtures\formatters\DocumentFormatter;
use webdna\typesensesync\tests\Support\TestCollections;
use webdna\typesensesync\TypesenseSync;
use webdna\typesensesync\web\SectionController;
use yii\base\Event;
use yii\base\ModelEvent;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\MethodNotAllowedHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * The Typesense section through Craft's real controller dispatch: the one permission (BR-13;
 * TS-9, TN-1), the section only while connected (BR-19; TN-14), undeclared collections hidden
 * (TN-10's section half), and each action's write going live, or saved and queued when the push
 * fails (BR-4).
 */
class RulesControllerTest extends Unit
{
    /**
     * Every POST action, by route.
     */
    private const ACTIONS = [
        'rules/save', 'rules/delete', 'rules/reorder', 'rules/toggle', 'rules/push',
        'synonyms/save', 'synonyms/delete', 'synonyms/reorder', 'synonyms/toggle',
        'stopwords/save', 'stopwords/delete',
    ];

    private TypesenseSync $plugin;

    private TypesenseClient $admin;

    private string $prefix;

    private CmsEdition $edition;

    private string $controllerNamespace;

    private Section $news;

    protected function _before(): void
    {
        $this->plugin = TypesenseSync::getInstance();
        $this->prefix = 'it' . bin2hex(random_bytes(4)) . '_';
        // As in UtilityTest: the CLI makes the plugin pick its console controllers.
        $this->controllerNamespace = $this->plugin->controllerNamespace;
        $this->plugin->controllerNamespace = 'webdna\typesensesync\controllers';
        // Solo lets every user do everything; permissions only mean something on Pro.
        $this->edition = Craft::$app->edition;
        Craft::$app->edition = CmsEdition::Pro;
        Craft::$app->getProjectConfig()->writeYamlAutomatically = false;
        Craft::$app->getCache()->flush();
        Db::delete(RuleRecord::TABLE);
        Db::delete(SynonymRecord::TABLE);
        Db::delete(StopwordRecord::TABLE);
        Db::delete(SearchCountRecord::TABLE);
        Db::delete(InsightsUpdateRecord::TABLE);
        Db::delete(Table::QUEUE);

        $this->news = $this->createSection('news');
        $this->useSettings($this->settings());
        $this->admin = $this->plugin->client->createClient($this->settings(), 0);
        $this->plugin->collections->apply('content');
    }

    protected function _after(): void
    {
        Db::delete(RuleRecord::TABLE);
        Db::delete(SynonymRecord::TABLE);
        Db::delete(StopwordRecord::TABLE);
        Db::delete(SearchCountRecord::TABLE);
        Db::delete(InsightsUpdateRecord::TABLE);
        TestCollections::deleteAll($this->admin, $this->prefix);
        Craft::$app->getRequest()->setQueryParams([]);
        $this->plugin->targets->setSettings(null);
        $this->plugin->client->setClient(null);
        Craft::$app->getUser()->setIdentity(null);
        Craft::$app->edition = $this->edition;
        $this->plugin->controllerNamespace = $this->controllerNamespace;
        Craft::$app->getRequest()->setIsCpRequest(null);
        $_SERVER['REQUEST_METHOD'] = 'GET';
    }

    // BR-13 ------------------------------------------------------------------------------------

    public function testThePermissionsAreRegisteredUnderOneHeading(): void
    {
        $event = new RegisterUserPermissionsEvent(['permissions' => []]);
        Event::trigger(UserPermissions::class, UserPermissions::EVENT_REGISTER_PERMISSIONS, $event);
        $ours = array_values(array_filter($event->permissions, fn($group) => isset($group['permissions'][TypesenseSync::PERMISSION_RULES])));

        $this->assertCount(1, $ours);
        $this->assertSame([
            TypesenseSync::PERMISSION_RULES => ['label' => 'Manage Typesense rules'],
            TypesenseSync::PERMISSION_INSIGHTS => ['label' => 'View search insights'],
        ], $ours[0]['permissions'], 'two permissions side by side, neither nested in the other (BR-20)');
        $this->assertSame('typesense-sync:viewInsights', TypesenseSync::PERMISSION_INSIGHTS);
    }

    // BR-20 ------------------------------------------------------------------------------------

    public function testAViewOnlyUserOpensTheSectionButNoRulesSynonymsOrStopwords(): void
    {
        // TS-7 steps 1-2, TN-11.
        $rule = $this->savedRule('garden');
        $group = $this->savedGroup(['care home', 'nursing home']);
        $this->savedStopword('the');
        $this->plugin->rules->push('content');
        $before = $this->setItems();
        $user = $this->user(['accessCp', TypesenseSync::PERMISSION_INSIGHTS]);

        $this->assertSame(['label' => 'Typesense', 'url' => 'typesense', 'icon' => 'magnifying-glass'], $this->navItem($user), 'the nav item shows');

        // One collection: straight to its Insights tab, never to Rules.
        $insights = UrlHelper::cpUrl('typesense/content/insights');
        $this->assertSame($insights, $this->dispatch('rules/collections', [], $user, ['method' => 'GET'])->getHeaders()->get('Location'));
        $this->assertSame($insights, $this->dispatch('rules/collection', ['collection' => 'content'], $user, ['method' => 'GET'])->getHeaders()->get('Location'));

        foreach ($this->screens($rule, $group) as [$route, $params]) {
            if (in_array($route, ['rules/collections', 'rules/collection', 'insights/index'], true)) {
                continue;
            }

            $this->assertRefused(ForbiddenHttpException::class, $route, $params, $user, ['method' => 'GET']);
        }

        foreach (self::ACTIONS as $action) {
            $this->assertRefused(ForbiddenHttpException::class, $action, $this->validBody($action, $rule, $group), $user);
        }

        $this->assertSame([$rule->id], $this->ruleIds(), 'nothing added or deleted');
        $this->assertSame('garden', $this->plugin->rules->getRuleById((int)$rule->id)?->query);
        $this->assertSame(['care home', 'nursing home'], $this->plugin->rules->getSynonymGroupById((int)$group->id)?->words);
        $this->assertSame(1, (int)StopwordRecord::find()->count(), 'no stopword added or deleted');
        $this->assertSame($before, $this->setItems(), 'nothing pushed');
        $this->assertSame(0, $this->countJobs(), 'nothing queued');

        // Several collections: the page lists them, each leading to its Insights tab.
        $this->useSettings($this->settings(['collections' => ['content' => [], 'other' => []]]));
        $response = $this->dispatch('rules/collections', [], $user, ['method' => 'GET']);
        $this->assertSame(200, $response->getStatusCode());
        $html = $this->render($response);
        $this->assertStringContainsString('data-collection="other"', $html);
        $this->assertStringContainsString('typesense/other/insights', $html);
        $this->assertStringNotContainsString('typesense/other/rules', $html, 'no row leads to a tab they cannot open');
    }

    public function testAManagerKeepsEveryScreenAndLandsOnRules(): void
    {
        // Regression row 5: manageRules alone loses nothing it had in 1.1.
        $user = $this->user(['accessCp', TypesenseSync::PERMISSION_RULES]);

        $this->assertNotNull($this->navItem($user));
        $this->assertSame(UrlHelper::cpUrl('typesense/content/rules'), $this->dispatch('rules/collections', [], $user, ['method' => 'GET'])->getHeaders()->get('Location'));
        $this->assertSame(UrlHelper::cpUrl('typesense/content/rules'), $this->dispatch('rules/collection', ['collection' => 'content'], $user, ['method' => 'GET'])->getHeaders()->get('Location'));

        $response = $this->dispatch('rules/index', ['collection' => 'content'], $user, ['method' => 'GET']);
        $this->assertTrue($this->variables($response)['canManageRules']);
        $html = $this->render($response);

        foreach (['rules', 'synonyms', 'stopwords'] as $tab) {
            $this->assertStringContainsString('typesense/content/' . $tab, $html, $tab . ' tab');
        }
    }

    public function testATabRenderedWithoutManageRulesShowsNoRulesTabs(): void
    {
        // The layout's half of TS-7 step 1, ahead of the Insights tab that renders it for a viewer.
        $user = $this->user(['accessCp', TypesenseSync::PERMISSION_RULES]);
        $response = $this->dispatch('rules/index', ['collection' => 'content'], $user, ['method' => 'GET']);
        $html = Craft::$app->getView()->renderTemplate('typesense-sync/_section/layout.twig', ['canManageRules' => false] + $this->variables($response), View::TEMPLATE_MODE_CP);

        foreach (['rules', 'synonyms', 'stopwords'] as $tab) {
            $this->assertStringNotContainsString('typesense/content/' . $tab . '"', $html, $tab . ' tab');
        }
    }

    public function testWithoutThePermissionEveryScreenAndActionIs403AndNothingIsWritten(): void
    {
        // TS-9 step 1, TN-1.
        $rule = $this->savedRule('garden');
        $group = $this->savedGroup(['care home', 'nursing home']);
        $this->plugin->rules->push('content');
        $before = $this->setItems();
        $user = $this->user(['accessCp']);

        $this->assertNull($this->navItem($user), 'no nav item');

        foreach ($this->screens($rule, $group) as [$route, $params]) {
            $this->assertRefused(ForbiddenHttpException::class, $route, $params, $user, ['method' => 'GET']);
        }

        foreach (self::ACTIONS as $action) {
            $this->assertRefused(ForbiddenHttpException::class, $action, $this->validBody($action, $rule, $group), $user);
        }

        $this->assertSame([$rule->id], $this->ruleIds(), 'nothing added or deleted');
        $this->assertSame('garden', $this->plugin->rules->getRuleById((int)$rule->id)?->query);
        $this->assertTrue($this->plugin->rules->getRuleById((int)$rule->id)->enabled, 'not switched off');
        $this->assertSame(1, (int)SynonymRecord::find()->count());
        $this->assertSame(0, (int)StopwordRecord::find()->count(), 'no stopword added');
        $this->assertSame($before, $this->setItems(), 'nothing pushed');
        $this->assertSame(0, $this->countJobs(), 'nothing queued');
    }

    public function testAnAnonymousRequestIsRefused(): void
    {
        $rule = $this->savedRule('garden');

        $this->assertNull($this->navItem(null));
        $this->assertRefused(ForbiddenHttpException::class, 'rules/index', ['collection' => 'content'], null, ['method' => 'GET']);
        $this->assertRefused(ForbiddenHttpException::class, 'rules/delete', ['id' => $rule->id], null);
        $this->assertSame([$rule->id], $this->ruleIds());
    }

    public function testWithThePermissionTheNavItemShowsEveryScreenRendersAndSaveWorks(): void
    {
        // TS-9 step 2.
        $rule = $this->savedRule('garden');
        $group = $this->savedGroup(['care home', 'nursing home']);
        $user = $this->user(['accessCp', TypesenseSync::PERMISSION_RULES]);

        $this->assertSame(['label' => 'Typesense', 'url' => 'typesense', 'icon' => 'magnifying-glass'], $this->navItem($user));

        foreach ($this->screens($rule, $group) as [$route, $params]) {
            $response = $this->dispatch($route, $params, $user, ['method' => 'GET']);
            $this->assertContains($response->getStatusCode(), [200, 302], $route);
        }

        $entry = $this->saveEntry('Garden room');
        $response = $this->dispatch('rules/save', ['collection' => 'content', 'query' => '  hall ', 'matchType' => Rule::MATCH_EXACT, 'pins' => [$entry->id]], $user);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($response->data['live'] ?? null);
        $saved = $this->plugin->rules->getRules('content');
        $this->assertSame(['garden', 'hall'], array_map(fn(Rule $rule) => $rule->query, $saved), 'trimmed, added last');
        $this->assertSame(Rules::STATE_IN_STEP, $this->plugin->rules->state('content')[Rules::KIND_RULES]['state'], 'live');

        $response = $this->dispatch('synonyms/save', ['collection' => 'content', 'type' => 'oneWay', 'root' => 'care home', 'words' => [['word' => 'nursing home'], ['word' => ' ']]], $user);
        $this->assertSame(200, $response->getStatusCode());
        $groups = $this->plugin->rules->getSynonymGroups('content');
        $this->assertSame('care home', $groups[1]->root);
        $this->assertSame(['nursing home'], $groups[1]->words);
        $this->assertSame(Rules::STATE_IN_STEP, $this->plugin->rules->state('content')[Rules::KIND_SYNONYMS]['state']);
    }

    public function testAnAdminHasThePermissionWithoutBeingGrantedIt(): void
    {
        $admin = $this->user([], admin: true);

        $this->assertNotNull($this->navItem($admin));
        $this->assertSame(200, $this->dispatch('rules/index', ['collection' => 'content'], $admin, ['method' => 'GET'])->getStatusCode());
    }

    public function testTheNavItemSitsBeforeUtilities(): void
    {
        $user = $this->user(['accessCp', TypesenseSync::PERMISSION_RULES]);
        Craft::$app->getUser()->setIdentity($user);
        $event = new RegisterCpNavItemsEvent(['navItems' => [['url' => 'dashboard'], ['url' => 'utilities'], ['url' => 'settings']]]);
        (new Cp())->trigger(Cp::EVENT_REGISTER_CP_NAV_ITEMS, $event);

        $this->assertSame(['dashboard', 'typesense', 'utilities', 'settings'], array_column($event->navItems, 'url'));
    }

    public function testEveryPathOfTheSectionResolvesToItsScreen(): void
    {
        // §6 Interfaces: `admin/typesense…`, never the plugin handle (which Craft gates on accessPlugin-*).
        $event = new RegisterUrlRulesEvent(['rules' => []]);
        Event::trigger(UrlManager::class, UrlManager::EVENT_REGISTER_CP_URL_RULES, $event);
        $urlManager = Craft::$app->getUrlManager();
        $resolve = function(string $path) use ($event, $urlManager): ?array {
            foreach ($event->rules as $pattern => $route) {
                $request = new Request(['pathInfo' => $path]);
                $result = (new UrlRule(['pattern' => $pattern, 'route' => $route]))->parseRequest($urlManager, $request);

                if ($result !== false) {
                    return $result;
                }
            }

            return null;
        };

        $this->assertSame(['typesense-sync/rules/collections', []], $resolve('typesense'));
        $this->assertSame(['typesense-sync/rules/collection', ['collection' => 'content']], $resolve('typesense/content'));
        $this->assertSame(['typesense-sync/rules/index', ['collection' => 'content']], $resolve('typesense/content/rules'));
        $this->assertSame(['typesense-sync/rules/edit', ['collection' => 'content']], $resolve('typesense/content/rules/new'));
        $this->assertSame(['typesense-sync/rules/edit', ['collection' => 'content', 'ruleId' => '7']], $resolve('typesense/content/rules/7'));
        $this->assertSame(['typesense-sync/synonyms/index', ['collection' => 'content']], $resolve('typesense/content/synonyms'));
        $this->assertSame(['typesense-sync/synonyms/edit', ['collection' => 'content']], $resolve('typesense/content/synonyms/new'));
        $this->assertSame(['typesense-sync/synonyms/edit', ['collection' => 'content', 'groupId' => '3']], $resolve('typesense/content/synonyms/3'));
        $this->assertSame(['typesense-sync/stopwords/index', ['collection' => 'content']], $resolve('typesense/content/stopwords'));
        $this->assertSame(['typesense-sync/insights/index', ['collection' => 'content']], $resolve('typesense/content/insights'));
        $this->assertNull($resolve('typesense/content/stopwords/new'), 'words are added on the tab');
        $this->assertNull($resolve('typesense-sync/content/rules'));
    }

    public function testAPostNeedsCsrfPostAndTheCp(): void
    {
        $rule = $this->savedRule('garden');
        $user = $this->user(['accessCp', TypesenseSync::PERMISSION_RULES]);
        $body = ['id' => $rule->id];

        $this->assertRefused(BadRequestHttpException::class, 'rules/toggle', $body, $user, ['csrf' => false]);
        $this->assertRefused(MethodNotAllowedHttpException::class, 'rules/toggle', $body, $user, ['method' => 'GET']);
        $this->assertRefused(BadRequestHttpException::class, 'rules/toggle', $body, $user, ['cp' => false]);
        $this->assertTrue($this->plugin->rules->getRuleById((int)$rule->id)?->enabled);
    }

    // BR-19, TN-14 -----------------------------------------------------------------------------

    public function testUnconfiguredThereIsNoNavItemTheSectionSaysSoAndWritesAreRefused(): void
    {
        $user = $this->user(['accessCp', TypesenseSync::PERMISSION_RULES]);
        $this->useSettings($this->settings(['host' => '', 'apiKey' => '']));

        $this->assertNull($this->navItem($user));

        foreach ([['rules/collections', []], ['rules/index', ['collection' => 'content']], ['synonyms/edit', ['collection' => 'content']]] as [$route, $params]) {
            $this->assertSame('typesense-sync/_section/unconfigured.twig', $this->template($this->dispatch($route, $params, $user, ['method' => 'GET'])), $route);
        }

        $response = $this->dispatch('synonyms/save', ['collection' => 'content', 'words' => ['a', 'b']], $user);
        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(0, (int)SynonymRecord::find()->count(), 'nothing written');
    }

    public function testAnUnreachableClusterNeverBlocksTheScreens(): void
    {
        $rule = $this->savedRule('garden');
        $user = $this->user(['accessCp', TypesenseSync::PERMISSION_RULES]);
        $this->useSettings($this->settings(['port' => '1', 'connectTimeout' => 1, 'timeout' => 1]));

        $response = $this->dispatch('rules/index', ['collection' => 'content'], $user, ['method' => 'GET']);
        $variables = $this->variables($response);

        $this->assertSame([$rule->id], array_map(fn(Rule $rule) => $rule->id, $variables['rules']), 'rows from Craft');
        $this->assertSame(Rules::STATE_UNKNOWN, $variables['state'][Rules::KIND_RULES]['state']);
    }

    // BR-4 -------------------------------------------------------------------------------------

    public function testAFailedPushKeepsTheSaveSaysNotLiveYetAndQueuesARetry(): void
    {
        $entry = $this->saveEntry('Garden room');
        $user = $this->user(['accessCp', TypesenseSync::PERMISSION_RULES]);
        $this->useSettings($this->settings(['port' => '1', 'connectTimeout' => 1, 'timeout' => 1]));

        $response = $this->dispatch('rules/save', ['collection' => 'content', 'query' => 'garden', 'matchType' => Rule::MATCH_EXACT, 'pins' => [$entry->id]], $user);

        $this->assertSame(200, $response->getStatusCode(), 'the save succeeded');
        $this->assertFalse($response->data['live']);
        $this->assertStringStartsWith('Saved, not live yet: ', (string)$response->data['message']);
        $this->assertSame(1, (int)RuleRecord::find()->count());
        $this->assertSame(1, $this->countJobs(PushRules::class));

        // A page post (the form, the table's Status action) gets it as a warning, not a success.
        $response = $this->dispatch('rules/toggle', ['id' => $this->plugin->rules->getRules('content')[0]->id], $user, ['json' => false]);
        $this->assertSame(302, $response->getStatusCode());
        $this->assertStringStartsWith('Saved, not live yet: ', (string)(Craft::$app->getSession()->getFlash('cp-notification-error')[0] ?? ''));
        $this->assertNull(Craft::$app->getSession()->getFlash('cp-notification-success'));
    }

    public function testAnInvalidSaveIsRefusedWithItsErrorsAndWritesNothing(): void
    {
        $user = $this->user(['accessCp', TypesenseSync::PERMISSION_RULES]);
        $outside = $this->saveEntry('Elsewhere', $this->createSection('private'));

        $response = $this->dispatch('rules/save', ['collection' => 'content', 'query' => 'garden', 'matchType' => Rule::MATCH_EXACT, 'pins' => [$outside->id]], $user);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertArrayHasKey('pins', $response->data['errors'] ?? [], 'BR-8 refusal reaches the form');
        $this->assertSame(0, (int)RuleRecord::find()->count());
    }

    public function testDeleteReorderAndToggleEachPushTheWholeSet(): void
    {
        $user = $this->user(['accessCp', TypesenseSync::PERMISSION_RULES]);
        $a = $this->savedRule('garden');
        $b = $this->savedRule('hall');
        $this->plugin->rules->push('content');

        $this->dispatch('rules/reorder', ['collection' => 'content', 'ids' => json_encode([$b->id, $a->id])], $user);
        $this->assertSame(['hall', 'garden'], $this->setQueries(), 'reordered live');

        $response = $this->dispatch('rules/toggle', ['id' => $b->id], $user);
        $this->assertFalse($response->data['enabled']);
        $this->assertSame(['garden'], $this->setQueries(), 'switched off live');

        $this->dispatch('rules/delete', ['id' => $a->id], $user);
        $this->assertSame([$b->id], $this->ruleIds());
        $this->assertSame([], $this->setQueries(), 'deleted live');

        $group = $this->savedGroup(['care home', 'nursing home']);
        $this->dispatch('synonyms/delete', ['id' => $group->id], $user);
        $this->assertSame(0, (int)SynonymRecord::find()->count());
        $this->assertSame(Rules::STATE_IN_STEP, $this->plugin->rules->state('content')[Rules::KIND_SYNONYMS]['state']);
    }

    public function testPushNowPutsCraftsVersionBack(): void
    {
        $user = $this->user(['accessCp', TypesenseSync::PERMISSION_RULES]);
        $this->savedRule('garden');
        $this->admin->curationSets->upsert($this->prefix . 'content_rules', ['items' => []]);

        $response = $this->dispatch('rules/push', ['collection' => 'content'], $user);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['garden'], $this->setQueries());
    }

    // TN-10, the section half ------------------------------------------------------------------

    public function testAnUndeclaredCollectionIsNeitherListedNorReachable(): void
    {
        $user = $this->user(['accessCp', TypesenseSync::PERMISSION_RULES]);
        $orphan = $this->savedRule('garden');
        RuleRecord::updateAll(['collection' => 'gone'], ['id' => $orphan->id]);

        foreach ([['rules/index', ['collection' => 'gone']], ['synonyms/index', ['collection' => 'gone']], ['rules/edit', ['collection' => 'gone', 'ruleId' => $orphan->id]]] as [$route, $params]) {
            $this->assertRefused(NotFoundHttpException::class, $route, $params, $user, ['method' => 'GET']);
        }

        $this->assertRefused(NotFoundHttpException::class, 'rules/toggle', ['id' => $orphan->id], $user);
        $this->assertTrue($this->plugin->rules->getRuleById((int)$orphan->id)?->enabled, 'not touched');

        // One declared collection: straight to it.
        $response = $this->dispatch('rules/collections', [], $user, ['method' => 'GET']);
        $this->assertSame(302, $response->getStatusCode());
        $this->assertStringEndsWith('typesense/content/rules', (string)$response->getHeaders()->get('Location'));

        // Several: listed, the undeclared one not among them.
        $this->useSettings($this->settings(['collections' => ['content' => [], 'other' => []]]));
        $variables = $this->variables($this->dispatch('rules/collections', [], $user, ['method' => 'GET']));
        $this->assertSame(['content', 'other'], array_column($variables['collections'], 'handle'));
    }

    // 3.2 Screens ------------------------------------------------------------------------------

    public function testEveryScreenRendersInTheCp(): void
    {
        $user = $this->user(['accessCp', TypesenseSync::PERMISSION_RULES]);
        $hooks = [
            'rules/index' => 'data-ts-empty="rules"',
            'synonyms/index' => 'data-ts-empty="synonyms"',
            'stopwords/index' => 'data-ts-empty="stopwords"',
        ];

        // Empty states first, then every screen with a row in it.
        foreach ($hooks as $route => $hook) {
            $this->assertStringContainsString($hook, $this->render($this->dispatch($route, ['collection' => 'content'], $user, ['method' => 'GET'])));
        }

        $rule = $this->savedRule('garden');
        $group = $this->savedGroup(['care home', 'nursing home']);
        $this->savedStopword('the');
        $this->plugin->rules->push('content');
        $expected = [
            'rules/index' => 'data-ts-rules',
            'rules/edit' => 'data-ts-picker="pins"',
            'synonyms/index' => 'data-ts-synonyms',
            'synonyms/edit' => 'data-ts-form="synonyms"',
            'stopwords/index' => 'data-ts-stopwords',
        ];

        foreach ($this->screens($rule, $group) as [$route, $params]) {
            if (!isset($expected[$route])) {
                continue;
            }

            $html = $this->render($this->dispatch($route, $params, $user, ['method' => 'GET']));
            $this->assertStringContainsString($expected[$route], $html, $route);
            $this->assertStringNotContainsString('data-ts-banner', $html, $route . ': in step, so no banner');
        }

        $this->useSettings($this->settings(['collections' => ['content' => [], 'other' => []]]));
        $html = $this->render($this->dispatch('rules/collections', [], $user, ['method' => 'GET']));
        $this->assertStringContainsString('data-collection="other"', $html);
        $html = $this->render($this->dispatch('rules/index', ['collection' => 'content'], $user, ['method' => 'GET']));
        $this->assertStringContainsString('typesense/other/rules', $html, 'the collection switcher');
    }

    public function testTheRulesTabNamesEachStatusAndAScheduledRuleSaysSo(): void
    {
        $user = $this->user(['accessCp', TypesenseSync::PERMISSION_RULES]);
        $entry = $this->saveEntry('Hall');
        $tomorrow = ['date' => (new DateTime('+1 day'))->format('n/j/Y'), 'time' => '9:00 AM', 'timezone' => 'UTC'];

        // TS-2 step 3: Starts tomorrow reads Scheduled.
        $this->dispatch('rules/save', ['collection' => 'content', 'query' => 'hall', 'matchType' => Rule::MATCH_EXACT, 'pins' => [$entry->id], 'effectiveFrom' => $tomorrow], $user);
        $ended = $this->savedRule('garden');
        $ended->effectiveTo = new DateTime('-1 day');
        $this->assertTrue($this->plugin->rules->saveRule($ended));
        $off = $this->savedRule('pool');
        $this->dispatch('rules/toggle', ['id' => $off->id], $user);

        $rows = $this->variables($this->dispatch('rules/index', ['collection' => 'content'], $user, ['method' => 'GET']))['tableData'];

        $this->assertSame(
            ['hall' => 'Scheduled', 'garden' => 'Ended', 'pool' => 'Off'],
            array_combine(array_column($rows, 'title'), array_column($rows, 'statusLabel')),
        );
        $this->assertStringStartsWith('from ', $rows[0]['dates']);
        $this->assertSame([1, 0], [$rows[0]['pins'], $rows[0]['hides']]);
    }

    public function testARowLinksToItsEditScreenWhenCpUrlsCarryAQueryString(): void
    {
        // On a multi-site install cpUrl() ends in `?site=<handle>`, so a row's id must be part of
        // the path it is given, never appended after it (found in the craft5 browser pass).
        $user = $this->user(['accessCp', TypesenseSync::PERMISSION_RULES], true);
        $rule = $this->savedRule('garden');
        $group = $this->savedGroup(['care home', 'nursing home']);
        $sites = Craft::$app->getSites();
        $second = new Site([
            'groupId' => $sites->getPrimarySite()->groupId,
            'name' => 'Second',
            'handle' => 'second' . bin2hex(random_bytes(3)),
            'language' => 'en-US',
            'hasUrls' => false,
        ]);
        $this->assertTrue($sites->saveSite($second), implode(' ', $second->getFirstErrors()));
        $requested = new ReflectionProperty(CpHelper::class, '_requestedSite');

        try {
            Craft::$app->getUser()->setIdentity($user);
            $requested->setValue(null, null);
            $this->assertStringContainsString('site=', UrlHelper::cpUrl('typesense'), 'the CP URL carries the site');
            $rules = $this->variables($this->dispatch('rules/index', ['collection' => 'content'], $user, ['method' => 'GET']))['tableData'];
            $synonyms = $this->variables($this->dispatch('synonyms/index', ['collection' => 'content'], $user, ['method' => 'GET']))['tableData'];

            $this->assertSame(UrlHelper::cpUrl('typesense/content/rules/' . $rule->id), $rules[0]['url']);
            $this->assertSame(UrlHelper::cpUrl('typesense/content/synonyms/' . $group->id), $synonyms[0]['url']);
        } finally {
            $sites->deleteSite($second);
            $requested->setValue(null, null);
            Db::delete(Table::QUEUE);
        }
    }

    public function testTheBannerShowsDriftAndTheNextSaveClearsIt(): void
    {
        $user = $this->user(['accessCp', TypesenseSync::PERMISSION_RULES]);
        $rule = $this->savedRule('garden');
        $this->plugin->rules->push('content');
        // TS-6 step 1: an item changed in the dashboard.
        $this->admin->curationSets->upsert($this->prefix . 'content_rules', ['items' => [
            ['id' => 'rule-0001', 'rule' => ['query' => 'lawn', 'match' => 'exact'], 'excludes' => [['id' => '999']]],
        ]]);

        // Step 2: out of step, 1 item differs, with Push now, on either tab.
        $response = $this->dispatch('synonyms/index', ['collection' => 'content'], $user, ['method' => 'GET']);
        $banner = $this->variables($response)['banner'];
        $this->assertSame([[Rules::KIND_RULES, Rules::STATE_OUT_OF_STEP]], array_map(fn($line) => [$line['kind'], $line['state']], $banner['lines']));
        $this->assertStringContainsString('1 item differs', $banner['lines'][0]['text']);
        $this->assertTrue($banner['push']);
        $html = $this->render($response);
        $this->assertStringContainsString('data-state="out-of-step"', $html);
        $this->assertStringContainsString('data-ts-action="push"', $html);

        // Step 3: any save puts Craft's version back.
        $this->dispatch('rules/save', ['ruleId' => $rule->id, 'query' => 'garden'], $user);
        $this->assertSame([], $this->variables($this->dispatch('rules/index', ['collection' => 'content'], $user, ['method' => 'GET']))['banner']['lines']);
    }

    public function testAnUnreachableClusterShowsOneCantCheckLineAndNoPushNow(): void
    {
        $user = $this->user(['accessCp', TypesenseSync::PERMISSION_RULES]);
        $this->savedRule('garden');
        $this->useSettings($this->settings(['port' => '1', 'connectTimeout' => 1, 'timeout' => 1]));

        // TS-10 step 1: rules listed, "Can't check", nothing to push to.
        $response = $this->dispatch('rules/index', ['collection' => 'content'], $user, ['method' => 'GET']);
        $variables = $this->variables($response);

        $this->assertSame(['garden'], array_column($variables['tableData'], 'title'));
        $this->assertCount(1, $variables['banner']['lines'], 'one line for one failure');
        $this->assertSame(Rules::STATE_UNKNOWN, $variables['banner']['lines'][0]['state']);
        $this->assertStringStartsWith('Can’t check', $variables['banner']['lines'][0]['text']);
        $this->assertFalse($variables['banner']['push']);
        $this->assertStringNotContainsString('data-ts-action="push"', $this->render($response));
    }

    public function testEachStateHasItsBannerLine(): void
    {
        $row = fn(string $state, array $values = []) => $values + ['state' => $state, 'name' => 'x', 'exists' => true, 'linked' => true, 'differs' => 0, 'message' => null];

        $this->assertSame(['lines' => [], 'push' => false], SectionController::banner([
            Rules::KIND_RULES => $row(Rules::STATE_IN_STEP),
            Rules::KIND_SYNONYMS => $row(Rules::STATE_IN_STEP),
        ]));

        $banner = SectionController::banner([
            Rules::KIND_RULES => $row(Rules::STATE_NOT_LIVE, ['linked' => false]),
            Rules::KIND_SYNONYMS => $row(Rules::STATE_OUT_OF_STEP, ['differs' => 2]),
        ]);
        $this->assertSame(
            ['Rules are saved but not live yet (not linked). They go live on the next save, or now with Push now.', 'Synonyms are out of step: 2 items differ from what Craft holds, usually after an edit in the Typesense dashboard. The next save, or Push now, puts Craft’s version back.'],
            array_column($banner['lines'], 'text'),
        );
        $this->assertTrue($banner['push']);

        // Two different failures are a line each.
        $banner = SectionController::banner([
            Rules::KIND_RULES => $row(Rules::STATE_UNKNOWN, ['message' => 'one']),
            Rules::KIND_SYNONYMS => $row(Rules::STATE_UNKNOWN, ['message' => 'two']),
        ]);
        $this->assertSame([Rules::KIND_RULES, Rules::KIND_SYNONYMS], array_column($banner['lines'], 'kind'));
        $this->assertFalse($banner['push']);
    }

    /**
     * TN-2, TN-3, TN-6, TN-16 and BR-10 (TN-7, and one way with no main term) through the forms:
     * each refused, with its error on the field the screen shows, and nothing written.
     */
    public function testEachInvalidFormIsRefusedOnItsField(): void
    {
        $user = $this->user(['accessCp', TypesenseSync::PERMISSION_RULES]);
        $entry = $this->saveEntry('Garden room');
        $this->savedRule('garden');
        $many = array_map(fn(int $i) => (int)$this->saveEntry('Room ' . $i)->id, range(1, 21));
        $date = fn(string $when) => ['date' => (new DateTime($when))->format('n/j/Y'), 'time' => '9:00 AM', 'timezone' => 'UTC'];
        $rule = fn(array $body) => $body + ['collection' => 'content', 'query' => 'lawn', 'matchType' => Rule::MATCH_EXACT, 'pins' => [$entry->id]];

        $cases = [
            'TN-2 case differs' => ['rules/save', $rule(['query' => 'GARDEN']), 'query'],
            'TN-3 21 pins' => ['rules/save', $rule(['pins' => $many]), 'pins'],
            'TN-3 pinned and hidden' => ['rules/save', $rule(['hides' => [$entry->id]]), 'pins'],
            'TN-6 ends before starts' => ['rules/save', $rule(['effectiveFrom' => $date('+2 days'), 'effectiveTo' => $date('+1 day')]), 'effectiveTo'],
            'TN-16 256 characters' => ['rules/save', $rule(['query' => str_repeat('a', 256)]), 'query'],
            'TN-16 only spaces' => ['rules/save', $rule(['query' => '   ']), 'query'],
            'TN-7 one word' => ['synonyms/save', ['collection' => 'content', 'words' => [['word' => 'care home']]], 'words'],
            'TN-7 51 words' => ['synonyms/save', ['collection' => 'content', 'words' => array_map(fn(int $i) => ['word' => 'w' . $i], range(1, 51))], 'words'],
            'one way, no main term' => ['synonyms/save', ['collection' => 'content', 'type' => 'oneWay', 'root' => ' ', 'words' => [['word' => 'a'], ['word' => 'b']]], 'root'],
        ];

        foreach ($cases as $name => [$route, $body, $field]) {
            $response = $this->dispatch($route, $body, $user);
            $this->assertSame(400, $response->getStatusCode(), $name);
            $this->assertArrayHasKey($field, $response->data['errors'] ?? [], $name);
        }

        $this->assertSame(1, (int)RuleRecord::find()->count(), 'nothing written');
        $this->assertSame(0, (int)SynonymRecord::find()->count(), 'nothing written');

        // A failed form comes back with its values and the error under the field.
        $failed = new Rule(['collection' => 'content', 'query' => 'GARDEN', 'pins' => [$entry->id]]);
        $failed->addError('query', 'This collection already has a rule for “GARDEN” with this match.');
        $html = $this->render($this->dispatch('rules/edit', ['collection' => 'content', 'rule' => $failed], $user, ['method' => 'GET']));
        $this->assertStringContainsString('already has a rule for “GARDEN”', $html);
        $this->assertStringContainsString('value="GARDEN"', $html);

        $group = new SynonymGroup(['collection' => 'content', 'words' => ['a', 'b']]);
        // As the controller leaves it; Craft's constructor would typecast '' to null.
        $group->root = '';
        $group->addError('root', 'Enter the main term, or choose All equal.');
        $html = $this->render($this->dispatch('synonyms/edit', ['collection' => 'content', 'group' => $group], $user, ['method' => 'GET']));
        $this->assertStringContainsString('Enter the main term', $html);
        $this->assertStringNotContainsString('id="ts-type-oneWay" class="hidden"', $html, 'the form stays on One way');
    }

    /**
     * BR-8: the pickers offer exactly the sections feeding the collection, and pins posted by
     * several pickers arrive as one list in picker order.
     */
    public function testThePickersOfferOnlyTheCollectionsSources(): void
    {
        $user = $this->user(['accessCp', TypesenseSync::PERMISSION_RULES]);
        $other = $this->createSection('other');
        $a = $this->saveEntry('Garden room');
        $b = $this->saveEntry('Garden hall');

        $pickers = $this->plugin->rules->pickers('content');

        $this->assertSame([Entry::class], array_column($pickers, 'elementType'));
        $this->assertSame(['section:' . $this->news->uid], $pickers[0]['sources'], 'not section:' . $other->uid);
        $this->assertSame(Craft::$app->getSites()->getPrimarySite()->id, $pickers[0]['siteId']);

        $response = $this->dispatch('rules/save', ['collection' => 'content', 'query' => 'garden', 'matchType' => Rule::MATCH_EXACT, 'pins' => [['', $b->id, $a->id], ''], 'hides' => ['']], $user);
        $this->assertTrue($response->data['live'] ?? null);
        $rule = $this->plugin->rules->getRules('content')[0];
        $this->assertSame([$b->id, $a->id], $rule->pins);

        $variables = $this->variables($this->dispatch('rules/edit', ['collection' => 'content', 'ruleId' => $rule->id], $user, ['method' => 'GET']));
        $this->assertSame([$b->id, $a->id], array_map(fn(Entry $entry) => $entry->id, $variables['pickers'][0]['pinned']), 'shown in pin order');
    }

    public function testAlsoMatchSynonymsIsASwitchThatSavesAndReloads(): void
    {
        // TS-12's CP half (BR-23).
        $user = $this->user(['accessCp', TypesenseSync::PERMISSION_RULES]);
        $entry = $this->saveEntry('Garden room');

        $html = $this->render($this->dispatch('rules/edit', ['collection' => 'content'], $user, ['method' => 'GET']));
        $this->assertStringContainsString('Also match synonyms', $html);
        $this->assertMatchesRegularExpression('/<button[^>]*id="matchSynonyms"[^>]*class="lightswitch"/', $html, 'off for a new rule');

        $response = $this->dispatch('rules/save', ['collection' => 'content', 'query' => 'care home', 'matchType' => Rule::MATCH_EXACT, 'matchSynonyms' => '1', 'pins' => [$entry->id]], $user);
        $this->assertTrue($response->data['live'] ?? null);
        $rule = $this->plugin->rules->getRules('content')[0];
        $this->assertTrue($rule->matchSynonyms);
        $this->assertTrue($this->plugin->rules->desiredSet('content', Rules::KIND_RULES)['items'][0]['rule']['synonyms'] ?? null);
        $this->assertSame(Rules::STATE_IN_STEP, $this->plugin->rules->state('content')[Rules::KIND_RULES]['state']);

        $html = $this->render($this->dispatch('rules/edit', ['collection' => 'content', 'ruleId' => $rule->id], $user, ['method' => 'GET']));
        $this->assertMatchesRegularExpression('/<button[^>]*id="matchSynonyms"[^>]*class="lightswitch on"/', $html, 'on when reloaded');

        $this->dispatch('rules/save', ['ruleId' => $rule->id, 'matchSynonyms' => ''], $user);
        $this->assertFalse($this->plugin->rules->getRuleById((int)$rule->id)?->matchSynonyms);
        $this->assertArrayNotHasKey('synonyms', $this->plugin->rules->desiredSet('content', Rules::KIND_RULES)['items'][0]['rule']);
    }

    /**
     * The admin table posts reorder as `ids` alone and its Status action as `ids[]` + `enabled`.
     */
    public function testTheAdminTablesPostsWork(): void
    {
        $user = $this->user(['accessCp', TypesenseSync::PERMISSION_RULES]);
        $a = $this->savedRule('garden');
        $b = $this->savedRule('hall');
        $this->plugin->rules->push('content');

        $this->dispatch('rules/reorder', ['ids' => json_encode([(string)$b->id, (string)$a->id]), 'startPosition' => 1], $user);
        $this->assertSame(['hall', 'garden'], $this->setQueries());

        $response = $this->dispatch('rules/toggle', ['ids' => [$a->id, $b->id], 'enabled' => '0'], $user);
        $this->assertFalse($response->data['enabled']);
        $this->assertSame([], $this->setQueries(), 'both off, one push');

        $this->dispatch('rules/toggle', ['ids' => [$a->id], 'enabled' => '1'], $user);
        $this->assertSame(['garden'], $this->setQueries());
    }

    // 1.4 Stopwords tab (insights spec BR-1, BR-2, TS-2, TS-3, TN-15) ---------------------------

    public function testAStopwordIsOneWordStoredOnceInLowerCaseAndGoesLive(): void
    {
        // TS-2 step 1, AC-2: each a save of its own.
        $user = $this->user(['accessCp', TypesenseSync::PERMISSION_RULES]);

        foreach (['care home', 'care-home'] as $phrase) {
            $response = $this->dispatch('stopwords/save', ['collection' => 'content', 'words' => $phrase], $user);
            $this->assertSame(400, $response->getStatusCode(), $phrase);
            $this->assertSame([sprintf('“%s”: One word per entry.', $phrase)], $response->data['errors']['words'] ?? null, $phrase);
            $this->assertSame(0, (int)StopwordRecord::find()->count(), $phrase . ': nothing saved');
        }

        $response = $this->dispatch('stopwords/save', ['collection' => 'content', 'words' => '  The '], $user);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($response->data['live'] ?? null);
        $this->assertSame('Stopword added.', $response->data['message'] ?? null);
        $this->assertSame(['the'], $this->stopwords());
        $this->assertSame(['the'], $this->liveStopwords(), 'pushed');
        $this->assertSame(Rules::STATE_IN_STEP, $this->plugin->rules->state('content')[Rules::KIND_STOPWORDS]['state']);

        $response = $this->dispatch('stopwords/save', ['collection' => 'content', 'words' => 'the'], $user);
        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(['“the” is already a stopword.'], $response->data['errors']['words'] ?? null);
        $this->assertSame(['the'], $this->stopwords(), 'stored once');
    }

    public function testAddingSeveralWordsIsAllOrNothing(): void
    {
        $user = $this->user(['accessCp', TypesenseSync::PERMISSION_RULES]);

        // AC-2: one refused line saves none of them, and every reason is given.
        $response = $this->dispatch('stopwords/save', ['collection' => 'content', 'words' => "please\nthe garden\nnear\nnot-one"], $user);
        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(['“the garden”: One word per entry.', '“not-one”: One word per entry.'], $response->data['errors']['words'] ?? null);
        $this->assertSame([], $this->stopwords(), 'nothing saved');

        // Blank lines skipped, a repeat added once, Windows line ends split too.
        $response = $this->dispatch('stopwords/save', ['collection' => 'content', 'words' => "please\r\n\r\nPlease\r\n near "], $user);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Stopwords added.', $response->data['message'] ?? null);
        $this->assertSame(['near', 'please'], $this->stopwords());
        $this->assertSame(['near', 'please'], $this->liveStopwords());

        $response = $this->dispatch('stopwords/save', ['collection' => 'content', 'words' => " \n "], $user);
        $this->assertSame(400, $response->getStatusCode(), 'nothing typed');
    }

    public function testTheLimitCountsTheWordsBeingAdded(): void
    {
        // TS-2 step 2.
        $user = $this->user(['accessCp', TypesenseSync::PERMISSION_RULES]);
        $now = Db::prepareDateForDb(new DateTime());
        Db::batchInsert(StopwordRecord::TABLE, ['collection', 'word', 'dateCreated', 'dateUpdated', 'uid'], array_map(
            fn(int $i) => ['content', 'w' . $i, $now, $now, StringHelper::UUID()],
            range(1, Stopword::MAX_WORDS - 1),
        ));

        $response = $this->dispatch('stopwords/save', ['collection' => 'content', 'words' => "alpha\nbeta\ngamma"], $user);
        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(['A collection can have at most 1000 stopwords.'], $response->data['errors']['words'] ?? null, 'said once');
        $this->assertSame(Stopword::MAX_WORDS - 1, (int)StopwordRecord::find()->count(), 'the first word rolled back too');

        $this->assertSame(200, $this->dispatch('stopwords/save', ['collection' => 'content', 'words' => 'alpha'], $user)->getStatusCode());
        $this->assertSame(Stopword::MAX_WORDS, (int)StopwordRecord::find()->count());
    }

    public function testAWordAnotherEditorAddedFirstIsAlreadyAStopword(): void
    {
        // TN-15: both saves pass validation, and the other editor's row lands between this save's
        // validation and its insert, so the unique key refuses it. The other row is written on
        // the same connection: the suite runs each test in one transaction whose locks block any
        // other connection's insert, so a committed race cannot be staged here. That the key
        // leaves one row is StopwordTest's (1.1).
        $user = $this->user(['accessCp', TypesenseSync::PERMISSION_RULES]);
        $raced = 0;
        $handler = function(ModelEvent $event) use (&$raced): void {
            $record = $event->sender;
            assert($record instanceof StopwordRecord);

            if ($record->word !== 'the' || $raced++ > 0) {
                return;
            }

            $now = Db::prepareDateForDb(new DateTime());
            Db::insert(StopwordRecord::TABLE, ['collection' => 'content', 'word' => 'the', 'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => StringHelper::UUID()]);
        };
        Event::on(StopwordRecord::class, ActiveRecord::EVENT_BEFORE_INSERT, $handler);

        try {
            $response = $this->dispatch('stopwords/save', ['collection' => 'content', 'words' => "near\nthe"], $user);
        } finally {
            Event::off(StopwordRecord::class, ActiveRecord::EVENT_BEFORE_INSERT, $handler);
        }

        $this->assertSame(1, $raced, 'the race was staged');
        $this->assertSame(400, $response->getStatusCode(), 'refused, not a server error');
        $this->assertSame(['“the” is already a stopword.'], $response->data['errors']['words'] ?? null);
        $this->assertSame([], $this->stopwords(), '"near" rolled back with it');

        // The same word again, now that the other editor's row is plainly there.
        $this->savedStopword('the');
        $this->assertSame(['“the” is already a stopword.'], $this->dispatch('stopwords/save', ['collection' => 'content', 'words' => 'the'], $user)->data['errors']['words'] ?? null);
    }

    public function testDeletePushesTheSetAndStopwordsHaveNoOrderOrSwitch(): void
    {
        $user = $this->user(['accessCp', TypesenseSync::PERMISSION_RULES]);
        $the = $this->savedStopword('the');
        $near = $this->savedStopword('near');
        $this->plugin->rules->push('content');

        $response = $this->dispatch('stopwords/delete', ['id' => $the->id], $user);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Stopword deleted.', $response->data['message'] ?? null);
        $this->assertSame(['near'], $this->liveStopwords());

        $this->dispatch('stopwords/delete', ['id' => $near->id], $user);
        $this->assertSame([Rules::EMPTY_STOPWORD], $this->liveStopwords(), 'the set stays, with its placeholder (BR-1)');

        $this->assertRefused(NotFoundHttpException::class, 'stopwords/delete', ['id' => $near->id], $user);
        $this->assertRefused(NotFoundHttpException::class, 'stopwords/reorder', ['collection' => 'content', 'ids' => '[]'], $user);
        $this->assertRefused(NotFoundHttpException::class, 'stopwords/toggle', ['id' => $near->id], $user);
        // A synonym group's id is not a stopword's.
        $group = $this->savedGroup(['care home', 'nursing home']);
        $this->assertRefused(NotFoundHttpException::class, 'stopwords/delete', ['id' => $group->id + 100000], $user);
        $this->assertSame(1, (int)SynonymRecord::find()->count());
    }

    public function testAFailedStopwordPushKeepsTheWordAndQueuesARetry(): void
    {
        // TS-3 step 1, AC-3; a page post, as the tab's form is.
        $user = $this->user(['accessCp', TypesenseSync::PERMISSION_RULES]);
        $this->useSettings($this->settings(['port' => '1', 'connectTimeout' => 1, 'timeout' => 1]));

        $response = $this->dispatch('stopwords/save', ['collection' => 'content', 'words' => 'please'], $user, ['json' => false]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertStringEndsWith('typesense/content/stopwords', (string)$response->getHeaders()->get('Location'));
        $this->assertStringStartsWith('Saved, not live yet: ', (string)(Craft::$app->getSession()->getFlash('cp-notification-error')[0] ?? ''));
        $this->assertSame(['please'], $this->stopwords());
        $this->assertSame(1, $this->countJobs(PushRules::class));
    }

    public function testTheTabShowsTheWordsARefusalAndTheCollectionsCount(): void
    {
        $user = $this->user(['accessCp', TypesenseSync::PERMISSION_RULES]);

        // A refused add comes back with what was typed and why.
        $html = $this->render($this->dispatch('stopwords/index', ['collection' => 'content', 'words' => "care home\n<b>x</b>", 'errors' => ['“care home”: One word per entry.']], $user, ['method' => 'GET']));
        $this->assertStringContainsString('data-ts-empty="stopwords"', $html);
        $this->assertStringContainsString('“care home”: One word per entry.', $html);
        $this->assertStringContainsString("care home\n&lt;b&gt;x&lt;/b&gt;</textarea>", $html, 'escaped');
        $this->assertStringContainsString('typesense/content/stopwords', $html, 'the tab');

        $this->savedStopword('the');
        $this->savedStopword('near');
        $variables = $this->variables($this->dispatch('stopwords/index', ['collection' => 'content'], $user, ['method' => 'GET']));
        $this->assertSame(['near', 'the'], array_column($variables['tableData'], 'title'), 'alphabetical');
        $this->assertStringContainsString('2 of 1000 stopwords.', $this->render($this->dispatch('stopwords/index', ['collection' => 'content'], $user, ['method' => 'GET'])));

        $this->useSettings($this->settings(['collections' => ['content' => [], 'other' => []]]));
        $this->plugin->collections->apply('other');
        $this->plugin->rules->push('content');
        $response = $this->dispatch('rules/collections', [], $user, ['method' => 'GET']);
        $this->assertSame([2, 0], array_column($this->variables($response)['collections'], 'stopwords'));
        $html = $this->render($response);
        $this->assertStringContainsString('<th scope="col">Stopwords</th>', $html);
        $this->assertMatchesRegularExpression('/data-ts-set="stopwords" data-ts-set-state="in-step">\s*<span[^>]*><\/span>\s*Stopwords:/', $html);
    }

    // Insights tab (insights spec BR-13, BR-18, BR-19, BR-21, BR-23) -----------------------------

    public function testInsightsShowEachPeriodsFiguresAndTheirChangeFromCraftAlone(): void
    {
        // TS-5 through the page (AC-5, AC-6, BR-18). The port leads nowhere: nothing on the page
        // may ask Typesense, so it renders whole and with no banner.
        $this->useSettings($this->settings(['port' => '1', 'connectTimeout' => 1, 'timeout' => 1] + $this->insightsValues()));
        $this->updated(-40);
        $this->updated(0);
        $this->counted(SearchCountRecord::KIND_POPULAR, 'garden', 0, 5);
        $this->counted(SearchCountRecord::KIND_POPULAR, 'garden', -8, 3);
        $this->counted(SearchCountRecord::KIND_POPULAR, 'theatre', -2, 2);
        $this->counted(SearchCountRecord::KIND_POPULAR, 'room', -20, 4);
        $this->counted(SearchCountRecord::KIND_POPULAR, 'shed', -6, 2);
        $this->counted(SearchCountRecord::KIND_POPULAR, 'shed', -10, 4);
        $this->counted(SearchCountRecord::KIND_NOHITS, 'nursing hom', -1, 41);
        $user = $this->user(['accessCp', TypesenseSync::PERMISSION_INSIGHTS]);

        $response = $this->dispatch('insights/index', ['collection' => 'content'], $user, ['method' => 'GET']);
        $variables = $this->variables($response);
        $this->assertSame('typesense-sync/insights/_index.twig', $this->template($response));
        $this->assertSame(InsightsController::STATE_FIGURES, $variables['insightsState']);
        $this->assertSame(7, $variables['days'], 'the last 7 days show first');
        $this->assertSame([['garden', 5, 67], ['shed', 2, -50], ['theatre', 2, null]], array_map(fn(array $row) => [$row['query'], $row['searches'], $row['change']], $variables['popular']));
        $this->assertSame([['nursing hom', 41]], array_map(fn(array $row) => [$row['query'], $row['searches']], $variables['nohits']));
        $this->assertFalse($variables['queued'], 'updated today, so nothing queued');
        $html = $this->render($response);
        $this->assertStringContainsString('data-ts-insights="figures"', $html);
        $this->assertSame(3, substr_count($html, 'data-ts-insights-row data-change'), 'three popular rows');
        $this->assertStringContainsString('Up 67%', $html);
        $this->assertStringContainsString('Down 50%', $html);
        $this->assertStringContainsString('>New<', $html);
        $this->assertStringContainsString('data-ts-last-updated', $html);
        $this->assertStringNotContainsString('data-ts-banner', $html, 'no set state on Insights');

        $thirty = $this->variables($this->dispatch('insights/index', ['collection' => 'content'], $user, ['method' => 'GET', 'query' => ['days' => '30']]));
        $this->assertSame(30, $thirty['days']);
        $this->assertSame([['garden', 8, null], ['shed', 6, null], ['room', 4, null], ['theatre', 2, null]], array_map(fn(array $row) => [$row['query'], $row['searches'], $row['change']], $thirty['popular']));

        $ninety = $this->variables($this->dispatch('insights/index', ['collection' => 'content'], $user, ['method' => 'GET', 'query' => ['days' => '90']]));
        $this->assertSame(90, $ninety['days']);
        $this->assertCount(4, $ninety['popular']);

        foreach (['13', 'x', ''] as $days) {
            $this->assertSame(7, $this->variables($this->dispatch('insights/index', ['collection' => 'content'], $user, ['method' => 'GET', 'query' => ['days' => $days]]))['days'], 'a period not offered is 7 days: ' . $days);
        }

        Db::delete(SearchCountRecord::TABLE, ['day' => $this->day(-1)]);
        $empty = $this->render($this->dispatch('insights/index', ['collection' => 'content'], $user, ['method' => 'GET']));
        $this->assertStringContainsString('No searches without results in the last 7 days.', $empty);
    }

    public function testFromANoResultsSearchToASynonymOrARuleInTwoClicks(): void
    {
        // TS-6 (AC-7, BR-19).
        $this->useSettings($this->settings($this->insightsValues()));
        $this->updated(-1);
        $this->updated(0);
        $this->counted(SearchCountRecord::KIND_NOHITS, 'nursing hom', 0, 41);
        $this->counted(SearchCountRecord::KIND_NOHITS, 'care hom', 0, 3);
        $user = $this->user(['accessCp', TypesenseSync::PERMISSION_RULES]);
        $off = $this->savedGroup(['care hom', 'care home']);
        $off->enabled = false;
        $this->assertTrue($this->plugin->rules->saveSynonymGroup($off));
        $entry = $this->saveEntry('Nursing homes');

        $row = $this->noHitsRow($user, 'nursing hom');
        $this->assertFalse($row['hasSynonym']);
        $this->assertFalse($row['hasRule']);
        $this->assertSame(UrlHelper::cpUrl('typesense/content/synonyms/new', ['word' => 'nursing hom']), $row['addSynonymUrl']);
        $this->assertSame(UrlHelper::cpUrl('typesense/content/rules/new', ['query' => 'nursing hom']), $row['addRuleUrl']);
        $this->assertFalse($this->noHitsRow($user, 'care hom')['hasSynonym'], 'a group switched off does not count');
        $html = $this->render($this->dispatch('insights/index', ['collection' => 'content'], $user, ['method' => 'GET']));
        $this->assertStringContainsString('data-ts-action="add-synonym"', $html);
        $this->assertStringContainsString('data-ts-action="add-rule"', $html);

        // Add synonym: the form opens with the search as its first word, and nothing is saved yet.
        $form = $this->dispatch('synonyms/edit', ['collection' => 'content'], $user, ['method' => 'GET', 'query' => ['word' => ' nursing hom ']]);
        $this->assertSame(['nursing hom'], $this->variables($form)['group']->words);
        $this->assertNull($this->variables($form)['group']->id);
        $this->assertMatchesRegularExpression('/name="words\[0\]\[word\]"[^>]*>nursing hom<\/textarea>/', $this->render($form));
        $this->assertSame(1, (int)SynonymRecord::find()->count(), 'nothing saved by opening the form');

        $this->dispatch('synonyms/save', ['collection' => 'content', 'words' => ['nursing hom', 'nursing home']], $user);
        $this->assertTrue($this->noHitsRow($user, 'nursing hom')['hasSynonym']);
        $this->assertFalse($this->noHitsRow($user, 'nursing hom')['hasRule']);
        $this->assertStringContainsString('Has a synonym', $this->render($this->dispatch('insights/index', ['collection' => 'content'], $user, ['method' => 'GET'])));

        // Add rule: the form opens with the search as its query, match Exact.
        $form = $this->dispatch('rules/edit', ['collection' => 'content'], $user, ['method' => 'GET', 'query' => ['query' => 'nursing hom']]);
        $this->assertSame('nursing hom', $this->variables($form)['rule']->query);
        $this->assertSame(Rule::MATCH_EXACT, $this->variables($form)['rule']->matchType);
        $this->assertSame([], $this->ruleIds(), 'nothing saved by opening the form');

        // An editor's own capitals still match (BR-19 is case-insensitive).
        $this->dispatch('rules/save', ['collection' => 'content', 'query' => 'Nursing Hom', 'matchType' => Rule::MATCH_EXACT, 'pins' => [$entry->id]], $user);
        $this->assertTrue($this->noHitsRow($user, 'nursing hom')['hasRule']);
        $html = $this->render($this->dispatch('insights/index', ['collection' => 'content'], $user, ['method' => 'GET']));
        $this->assertStringContainsString('data-ts-status="synonym rule"', $html);
        $this->assertStringContainsString('Has a synonym, Has a rule', $html);

        // Without a prefill the new forms are as they were.
        $this->assertSame([], $this->variables($this->dispatch('synonyms/edit', ['collection' => 'content'], $user, ['method' => 'GET']))['group']->words);
        $this->assertSame('', $this->variables($this->dispatch('rules/edit', ['collection' => 'content'], $user, ['method' => 'GET', 'query' => ['query' => ['x']]]))['rule']->query, 'only text prefills');
    }

    public function testAViewOnlyUserSeesInsightsAloneAndAManagerSeesTheAddButtons(): void
    {
        // TS-7 steps 1 and 3 (AC-8, BR-20).
        $this->useSettings($this->settings($this->insightsValues()));
        $this->updated(-1);
        $this->updated(0);
        $this->counted(SearchCountRecord::KIND_NOHITS, 'nursing hom', 0, 41);
        $viewer = $this->user(['accessCp', TypesenseSync::PERMISSION_INSIGHTS]);
        $manager = $this->user(['accessCp', TypesenseSync::PERMISSION_RULES]);

        $response = $this->dispatch('insights/index', ['collection' => 'content'], $viewer, ['method' => 'GET']);
        $this->assertSame(200, $response->getStatusCode());
        $variables = $this->variables($response);
        $this->assertFalse($variables['canManageRules']);
        $this->assertNull($variables['nohits'][0]['addSynonymUrl']);
        $this->assertNull($variables['nohits'][0]['addRuleUrl']);
        $html = $this->render($response);
        // One tab is no tab strip: Craft draws one only for two or more.
        $this->assertStringContainsString('data-ts-insights="figures"', $html);

        foreach (['rules', 'synonyms', 'stopwords'] as $tab) {
            $this->assertStringNotContainsString('typesense/content/' . $tab . '"', $html, $tab . ' tab');
        }

        $this->assertStringNotContainsString('data-ts-action="add-', $html, 'no Add buttons');
        $this->assertStringNotContainsString('typesense/content/synonyms/new', $html);

        $html = $this->render($this->dispatch('insights/index', ['collection' => 'content'], $manager, ['method' => 'GET']));

        foreach (['rules', 'synonyms', 'stopwords', 'insights'] as $tab) {
            $this->assertStringContainsString('typesense/content/' . $tab, $html, $tab . ' tab');
        }

        $this->assertStringContainsString('data-ts-action="add-synonym"', $html);

        // The base class's row actions mean nothing here: 403 for a viewer, 404 for a manager.
        foreach (['insights/delete' => ['id' => 1], 'insights/reorder' => ['ids' => '[]'], 'insights/toggle' => ['id' => 1]] as $action => $body) {
            $this->assertRefused(ForbiddenHttpException::class, $action, $body, $viewer);
            $this->assertRefused(NotFoundHttpException::class, $action, $body, $manager);
        }

        $this->assertRefused(NotFoundHttpException::class, 'insights/index', ['collection' => 'nope'], $viewer, ['method' => 'GET']);
    }

    public function testEveryInsightsEmptyStateSaysWhyAndWhatHappensNext(): void
    {
        // TS-8 steps 1-3 and 5 (AC-9), TN-5 (BR-23).
        $user = $this->user(['accessCp', TypesenseSync::PERMISSION_INSIGHTS]);
        $open = fn() => $this->dispatch('insights/index', ['collection' => 'content'], $user, ['method' => 'GET']);

        $this->useSettings($this->settings());
        $response = $open();
        $this->assertSame(InsightsController::STATE_OFF, $this->variables($response)['insightsState']);
        $this->assertStringContainsString('Insights are off for this collection.', $this->render($response));
        $this->assertSame(0, $this->countJobs(UpdateInsights::class), 'nothing queued while off');

        $this->useSettings($this->settings(['analytics' => ['enabled' => false]] + $this->insightsValues()));
        $response = $open();
        $this->assertSame(InsightsController::STATE_ANALYTICS_OFF, $this->variables($response)['insightsState']);
        $this->assertStringContainsString('<code>analytics.enabled</code>', $this->render($response));
        $this->assertSame(0, $this->countJobs(UpdateInsights::class), 'nothing queued while analytics are off');

        $this->useSettings($this->settings($this->insightsValues()));
        $response = $open();
        $this->assertSame(InsightsController::STATE_WAITING, $this->variables($response)['insightsState']);
        $this->assertStringContainsString('Figures appear after two daily updates', $this->render($response));

        $this->updated(-2);
        $response = $open();
        $this->assertSame(InsightsController::STATE_STARTED, $this->variables($response)['insightsState']);
        $this->assertSame($this->day(-2), $this->variables($response)['first']->format('Y-m-d'));
        $this->assertStringContainsString('Insights started on', $this->render($response));
        $this->assertStringContainsString('Figures appear after the next daily update.', $this->render($response));

        // TN-5: updates on two days, none found a search.
        $this->updated(0);
        $response = $open();
        $this->assertSame(InsightsController::STATE_UNRECORDED, $this->variables($response)['insightsState']);
        $html = $this->render($response);
        $this->assertStringContainsString('No searches have been recorded since', $html);
        $this->assertStringContainsString('The Typesense server may not have search analytics switched on.', $html);
        $this->assertStringNotContainsString('analytics are off', $html, 'never says they are off');

        // One search found, even only at the starting point: figures, however few.
        $this->counted(SearchCountRecord::KIND_POPULAR, 'garden', -2, 0);
        $response = $open();
        $this->assertSame(InsightsController::STATE_FIGURES, $this->variables($response)['insightsState']);
        $this->assertStringContainsString('No searches in the last 7 days.', $this->render($response));
    }

    public function testOpeningInsightsQueuesOneUpdateWhenTheLastIsADayOld(): void
    {
        // BR-13, TN-16.
        $this->useSettings($this->settings($this->insightsValues()));
        $user = $this->user(['accessCp', TypesenseSync::PERMISSION_INSIGHTS]);
        $open = fn() => $this->dispatch('insights/index', ['collection' => 'content'], $user, ['method' => 'GET']);

        // Never updated: the first visit queues one, the next does not.
        $first = $open();
        $this->assertTrue($this->variables($first)['queued']);
        $this->assertStringContainsString('data-ts-queued', $this->render($first));
        $this->assertFalse($this->variables($open())['queued']);
        $this->assertSame(1, $this->countJobs(UpdateInsights::class));
        $job = Craft::$app->getQueue()->serializer->unserialize((string)(new Query())->select(['job'])->from(Table::QUEUE)->scalar());
        $this->assertInstanceOf(UpdateInsights::class, $job);
        $this->assertSame('content', $job->collection);

        // 25 hours old: one job for two visits.
        Db::delete(Table::QUEUE);
        Craft::$app->getCache()->delete(Insights::lockKey('content'));
        $this->updated(-1, new DateTime('-25 hours'));
        $open();
        $open();
        $this->assertSame(1, $this->countJobs(UpdateInsights::class));

        // An hour old: none.
        Db::delete(Table::QUEUE);
        Db::delete(InsightsUpdateRecord::TABLE);
        Craft::$app->getCache()->delete(Insights::lockKey('content'));
        $this->updated(0, new DateTime('-1 hour'));
        $this->assertFalse($this->variables($open())['queued']);
        $this->assertSame(0, $this->countJobs(UpdateInsights::class));

        // The service's own clock: the same record is stale a day later.
        $this->assertTrue($this->plugin->insights->queueIfStale('content', new DateTime('+1 day')));
        $this->assertFalse($this->plugin->insights->queueIfStale('content', new DateTime('+1 day')), 'the lock holds');
    }

    public function testSearchTermsAreEscapedInBothTablesAndThePrefilledForms(): void
    {
        // TN-10 (BR-21).
        $term = '<script>alert("x")</script> & \'q\'';
        $this->useSettings($this->settings($this->insightsValues()));
        $this->updated(-1);
        $this->updated(0);
        $this->counted(SearchCountRecord::KIND_POPULAR, $term, 0, 3);
        $this->counted(SearchCountRecord::KIND_NOHITS, $term, 0, 2);
        $user = $this->user(['accessCp', TypesenseSync::PERMISSION_RULES]);

        $html = $this->render($this->dispatch('insights/index', ['collection' => 'content'], $user, ['method' => 'GET']));
        $this->assertStringNotContainsString($term, $html);
        $this->assertSame(2, substr_count($html, '&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt; &amp; &#039;q&#039;'), 'once in each table');

        foreach (['synonyms/edit' => 'word', 'rules/edit' => 'query'] as $route => $param) {
            $html = $this->render($this->dispatch($route, ['collection' => 'content'], $user, ['method' => 'GET', 'query' => [$param => $term]]));
            $this->assertStringNotContainsString($term, $html, $route);
            $this->assertStringContainsString('&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;', $html, $route . ' prefilled, escaped');
        }
    }

    // Helpers ----------------------------------------------------------------------------------

    /**
     * The screen a response would show, rendered as the CP renders it.
     */
    private function render(Response $response): string
    {
        $template = $this->template($response);
        $this->assertNotNull($template);

        return Craft::$app->getView()->renderTemplate($template, $this->variables($response), View::TEMPLATE_MODE_CP);
    }

    /**
     * The GET screens, each with the route params its URL rule gives it.
     *
     * @return list<array{string, array<string, mixed>}>
     */
    private function screens(Rule $rule, SynonymGroup $group): array
    {
        return [
            ['rules/collections', []],
            ['rules/collection', ['collection' => 'content']],
            ['rules/index', ['collection' => 'content']],
            ['rules/edit', ['collection' => 'content']],
            ['rules/edit', ['collection' => 'content', 'ruleId' => $rule->id]],
            ['synonyms/index', ['collection' => 'content']],
            ['synonyms/edit', ['collection' => 'content']],
            ['synonyms/edit', ['collection' => 'content', 'groupId' => $group->id]],
            ['stopwords/index', ['collection' => 'content']],
            ['insights/index', ['collection' => 'content']],
        ];
    }

    /**
     * A body each action would accept, so a refusal is down to who is asking.
     *
     * @return array<string, mixed>
     */
    private function validBody(string $action, Rule $rule, SynonymGroup $group): array
    {
        return match ($action) {
            'rules/save' => ['ruleId' => $rule->id, 'query' => 'changed'],
            'synonyms/save' => ['groupId' => $group->id, 'words' => ['x', 'y']],
            'stopwords/save' => ['collection' => 'content', 'words' => 'please'],
            'rules/reorder', 'synonyms/reorder', 'rules/push' => ['collection' => 'content', 'ids' => '[]'],
            'rules/delete', 'rules/toggle' => ['id' => $rule->id],
            default => ['id' => $group->id],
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
     * Dispatch as Craft would a CP request, with a JSON Accept header. A GET passes `$params` as
     * the URL rule's route params; a POST as the body.
     *
     * @param array<string, mixed> $params
     * @param array{cp?: bool, method?: string, csrf?: bool, json?: bool, query?: array<string, mixed>} $options
     */
    private function dispatch(string $route, array $params, ?User $user, array $options = []): Response
    {
        $request = Craft::$app->getRequest();
        $request->setQueryParams($options['query'] ?? []);
        Craft::$app->getUser()->setIdentity($user);
        $method = $options['method'] ?? 'POST';
        $_SERVER['REQUEST_METHOD'] = $method;
        $request->setIsCpRequest($options['cp'] ?? true);
        $accept = ($options['json'] ?? true) ? 'application/json' : 'text/html';
        $request->getHeaders()->set('Accept', $accept);
        // Accept is read once per request object.
        $request->setAcceptableContentTypes([$accept => ['q' => 1]]);
        $request->enableCsrfValidation = true;
        $body = $method === 'POST' ? $params : [];

        if ($options['csrf'] ?? true) {
            $body[$request->csrfParam] = $request->getCsrfToken(true);
        }

        $request->setBodyParams($body);
        Craft::$app->getResponse()->clear();
        Craft::$app->getResponse()->detachBehavior(TemplateResponseBehavior::NAME);
        $response = Craft::$app->runAction('typesense-sync/' . $route, $method === 'POST' ? [] : $params);
        $this->assertInstanceOf(Response::class, $response);

        return $response;
    }

    private function template(Response $response): ?string
    {
        $behavior = $response->getBehavior(TemplateResponseBehavior::NAME);

        return $behavior instanceof TemplateResponseBehavior ? $behavior->template : null;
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
     * @return array<string, mixed>|null
     */
    private function navItem(?User $user): ?array
    {
        Craft::$app->getUser()->setIdentity($user);

        return $this->plugin->sectionNavItem();
    }

    /**
     * @param string[] $permissions
     */
    private function user(array $permissions, bool $admin = false): User
    {
        $name = 'u' . bin2hex(random_bytes(4));
        $user = new User(['username' => $name, 'email' => $name . '@example.test', 'admin' => $admin]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($user, false), implode(' ', $user->getFirstErrors()));
        Craft::$app->getUserPermissions()->saveUserPermissions($user->id, $permissions);

        return $user;
    }

    private function savedRule(string $query): Rule
    {
        $entry = $this->saveEntry(ucfirst($query) . ' ' . bin2hex(random_bytes(3)));
        $rule = new Rule(['collection' => 'content', 'query' => $query, 'matchType' => Rule::MATCH_EXACT, 'pins' => [$entry->id]]);
        $this->assertTrue($this->plugin->rules->saveRule($rule), implode(' ', $rule->getFirstErrors()));

        return $rule;
    }

    /**
     * @param string[] $words
     */
    private function savedGroup(array $words): SynonymGroup
    {
        $group = new SynonymGroup(['collection' => 'content', 'words' => $words]);
        $this->assertTrue($this->plugin->rules->saveSynonymGroup($group), implode(' ', $group->getFirstErrors()));

        return $group;
    }

    private function savedStopword(string $word): Stopword
    {
        $stopword = new Stopword(['collection' => 'content', 'word' => $word]);
        $this->assertTrue($this->plugin->rules->saveStopword($stopword), implode(' ', $stopword->getFirstErrors()));

        return $stopword;
    }

    /**
     * @return string[]
     */
    private function stopwords(): array
    {
        return array_map(fn(Stopword $stopword) => $stopword->word, $this->plugin->rules->getStopwords('content'));
    }

    /**
     * The live stopwords set's words, sorted.
     *
     * @return string[]
     */
    private function liveStopwords(): array
    {
        $words = array_map('strval', (array)($this->plugin->rules->liveSet(Rules::KIND_STOPWORDS, $this->prefix . 'content_stopwords')['stopwords'] ?? []));
        sort($words);

        return $words;
    }

    /**
     * @return int[]
     */
    private function ruleIds(): array
    {
        return array_map(fn(Rule $rule) => (int)$rule->id, $this->plugin->rules->getRules('content'));
    }

    /**
     * Both live sets' items, to prove nothing was pushed.
     *
     * @return array<string, mixed>
     */
    private function setItems(): array
    {
        return [
            Rules::KIND_RULES => $this->plugin->rules->liveSet(Rules::KIND_RULES, $this->prefix . 'content_rules'),
            Rules::KIND_SYNONYMS => $this->plugin->rules->liveSet(Rules::KIND_SYNONYMS, $this->prefix . 'content_synonyms'),
        ];
    }

    /**
     * The live curation set's queries, in id order.
     *
     * @return string[]
     */
    private function setQueries(): array
    {
        $items = (array)($this->plugin->rules->liveSet(Rules::KIND_RULES, $this->prefix . 'content_rules')['items'] ?? []);
        usort($items, fn($a, $b) => strcmp((string)$a['id'], (string)$b['id']));

        return array_map(fn($item) => (string)$item['rule']['query'], $items);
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
            'collections' => ['content' => []],
            'sources' => [['handle' => $this->news->handle, 'collection' => 'content', 'formatter' => DocumentFormatter::class]],
        ]);
    }

    private function useSettings(Settings $settings): void
    {
        $this->plugin->targets->setSettings($settings);
        $this->plugin->client->setClient($settings->isConfigured() ? $this->plugin->client->createClient($settings, 0) : null);
    }

    private function createSection(string $name): Section
    {
        $handle = $name . substr($this->prefix, 2, 8);
        $entryType = new EntryType(['name' => ucfirst($name), 'handle' => $handle . 'Type']);
        // Without a title field in its layout, an entry's title is not saved.
        $layout = new FieldLayout(['type' => Entry::class]);
        $layout->setTabs([new FieldLayoutTab(['name' => 'Content', 'layout' => $layout, 'elements' => [new EntryTitleField()]])]);
        $entryType->setFieldLayout($layout);
        $this->assertTrue(Craft::$app->getEntries()->saveEntryType($entryType), implode(' ', $entryType->getFirstErrors()));

        $section = new Section([
            'name' => ucfirst($name),
            'handle' => $handle,
            'type' => Section::TYPE_CHANNEL,
            'siteSettings' => [new Section_SiteSettings([
                'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
                'enabledByDefault' => true,
                'hasUrls' => true,
                'uriFormat' => $name . '/{slug}',
                'template' => '_entry',
            ])],
        ]);
        $section->setEntryTypes([$entryType]);
        $this->assertTrue(Craft::$app->getEntries()->saveSection($section), implode(' ', $section->getFirstErrors()));

        return $section;
    }

    private function saveEntry(string $title, ?Section $section = null): Entry
    {
        $section ??= $this->news;
        $entry = new Entry([
            'sectionId' => $section->id,
            'typeId' => $section->getEntryTypes()[0]->id,
            'title' => $title,
            'slug' => ElementHelper::generateSlug($title),
        ]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($entry), implode(' ', $entry->getFirstErrors()));
        // The save queued its own sync; only what an action queues may be counted.
        Db::delete(Table::QUEUE);

        return $entry;
    }

    /**
     * Settings values that switch insights on for `content`.
     *
     * @return array<string, mixed>
     */
    private function insightsValues(): array
    {
        return [
            'collections' => ['content' => ['insights' => true]],
            'analytics' => ['enabled' => true],
        ];
    }

    /**
     * A UTC day, `$offset` days from today, as the counts table stores it.
     */
    private function day(int $offset): string
    {
        return (new DateTime('now', new DateTimeZone('UTC')))->modify(sprintf('%+d days', $offset))->format('Y-m-d');
    }

    /**
     * A daily update's record for `content`, last run at `$at` (now when null).
     */
    private function updated(int $offset, ?DateTime $at = null): void
    {
        $at = Db::prepareDateForDb($at ?? new DateTime());
        Db::insert(InsightsUpdateRecord::TABLE, ['collection' => 'content', 'day' => $this->day($offset), 'dateCreated' => $at, 'dateUpdated' => $at]);
    }

    /**
     * One day's count of a search for `content`.
     */
    private function counted(string $kind, string $query, int $offset, int $added): void
    {
        Db::insert(SearchCountRecord::TABLE, ['collection' => 'content', 'kind' => $kind, 'query' => $query, 'day' => $this->day($offset), 'total' => $added, 'added' => $added]);
    }

    /**
     * The Insights tab's row for one search that found nothing.
     *
     * @return array<string, mixed>
     */
    private function noHitsRow(User $user, string $query): array
    {
        $rows = $this->variables($this->dispatch('insights/index', ['collection' => 'content'], $user, ['method' => 'GET']))['nohits'];
        $found = array_values(array_filter($rows, fn(array $row) => $row['query'] === $query));
        $this->assertCount(1, $found, $query);

        return $found[0];
    }

    private function countJobs(?string $class = null): int
    {
        $rows = (new Query())->select(['job'])->from(Table::QUEUE)->where(['fail' => false])->column();
        $jobs = array_map(
            fn($job) => Craft::$app->getQueue()->serializer->unserialize(is_resource($job) ? stream_get_contents($job) : $job),
            $rows,
        );

        return count(array_filter($jobs, fn($job) => $class === null || $job instanceof $class));
    }
}

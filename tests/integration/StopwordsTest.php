<?php

namespace webdna\typesensesync\tests\integration;

use Codeception\Stub;
use Codeception\Test\Unit;
use Craft;
use craft\elements\Entry;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\helpers\Db;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use InvalidArgumentException;
use Typesense\Client as TypesenseClient;
use webdna\typesensesync\console\Controller;
use webdna\typesensesync\models\Settings;
use webdna\typesensesync\models\StopwordSet;
use webdna\typesensesync\records\StopwordPickRecord;
use webdna\typesensesync\services\Stopwords;
use webdna\typesensesync\tests\fixtures\formatters\DocumentFormatter;
use webdna\typesensesync\tests\Support\TestCollections;
use webdna\typesensesync\TypesenseSync;
use webdna\typesensesync\utilities\Utility;
use webdna\typesensesync\web\SectionController;
use yii\console\ExitCode;

/**
 * Stopword sets on the real server and each collection's pick (insights spec 1.1): the service,
 * the shipped `common_en`, and apply, setup, status, the utility and the banner shouting about a
 * missing pick (TS-11 steps 1, 2, 4, 5; TN-3; BR-1, BR-2, BR-4, BR-5).
 *
 * The suite's server is its own, so a test may delete and edit `common_en`;
 * `TestCollections::deleteAll()` puts it back as shipped.
 */
class StopwordsTest extends Unit
{
    private TypesenseSync $plugin;

    private TypesenseClient $admin;

    private string $prefix;

    private Section $section;

    protected function _before(): void
    {
        $this->plugin = TypesenseSync::getInstance();
        $this->prefix = 'it' . bin2hex(random_bytes(4)) . '_';
        Craft::$app->getProjectConfig()->writeYamlAutomatically = false;
        // Craft's console controllers refuse root unless this is set (the container runs as root).
        putenv('CRAFT_ALLOW_SUPERUSER=1');
        Db::delete(StopwordPickRecord::TABLE);
        $this->section = $this->createSection();
        $this->useSettings($this->settings());
        $this->admin = $this->plugin->client->createClient($this->settings(), 0);
    }

    protected function _after(): void
    {
        Db::delete(StopwordPickRecord::TABLE);
        TestCollections::deleteAll($this->admin, $this->prefix);
        $this->plugin->targets->setSettings(null);
        $this->plugin->client->setClient(null);
        putenv('CRAFT_ALLOW_SUPERUSER');
    }

    // Sets (BR-1, BR-2) ----------------------------------------------------------------------------

    public function testEverySetOnTheServerIsListedWhoeverMadeIt(): void
    {
        // TN-24: a set made outside the plugin is an ordinary set here.
        $this->admin->stopwords->put(['name' => $this->prefix . 'hand', 'stopwords' => ['near'], 'locale' => 'en']);

        $sets = $this->stopwords()->getSets();

        $this->assertArrayHasKey(Stopwords::COMMON_EN, $sets);
        $this->assertSame(['near'], $sets[$this->prefix . 'hand']->words);
        $this->assertSame('en', $sets[$this->prefix . 'hand']->locale);
        $this->assertFalse($sets[$this->prefix . 'hand']->isNew);
        $names = array_keys($sets);
        $sorted = $names;
        sort($sorted, SORT_STRING);
        $this->assertSame($sorted, $names, 'alphabetical');
        $this->assertNull($this->stopwords()->getSet($this->prefix . 'nope'));
    }

    public function testASavedSetReadsBackAsTheServerKeepsIt(): void
    {
        // BR-1: the screen shows the set as the server reads it back, folded.
        // As the screen will send a textarea: split first, since Craft typecasts a string assigned
        // to the array property into a list of one.
        $set = new StopwordSet(['name' => $this->prefix . 'words', 'locale' => 'en', 'words' => StopwordSet::normaliseWords("Café\nthe\n\nTHE")]);

        $this->assertTrue($this->stopwords()->saveSet($set), implode(' ', $set->getFirstErrors()));

        $this->assertFalse($set->isNew);
        $this->assertSame('en', $set->locale);
        $words = $set->words;
        sort($words);
        $this->assertSame(['cafe', 'the'], $words, 'lower case, folded, each once');

        // Probed 6 Nov 2026: 30.0 folds to ASCII only with no locale or `en`; another locale keeps
        // its accents (ß still reads ss). The screen shows whatever the server read back.
        $french = new StopwordSet(['name' => $this->prefix . 'mots', 'locale' => 'fr', 'words' => ['Café', 'École']]);
        $this->assertTrue($this->stopwords()->saveSet($french));
        $this->assertEqualsCanonicalizing(['café', 'école'], $french->words);
        $this->assertSame('fr', $this->stopwords()->getSet($this->prefix . 'mots')?->locale);
    }

    public function testANewSetUnderATakenNameOrWithAPhraseIsRefusedAndNothingIsSent(): void
    {
        // BR-2.
        $name = $this->prefix . 'words';
        $this->admin->stopwords->put(['name' => $name, 'stopwords' => ['near']]);

        $taken = new StopwordSet(['name' => $name, 'words' => ['the']]);
        $this->assertFalse($this->stopwords()->saveSet($taken));
        $this->assertSame(["A set named $name already exists."], $taken->getErrors('name'));
        $this->assertSame(['near'], $this->stopwords()->getSet($name)?->words, 'unchanged');

        $phrase = new StopwordSet(['name' => $this->prefix . 'other', 'words' => ['care home']]);
        $this->assertFalse($this->stopwords()->saveSet($phrase));
        $this->assertNull($this->stopwords()->getSet($this->prefix . 'other'), 'nothing sent');

        // An edit keeps its name, so the name being taken is the point.
        $edit = new StopwordSet(['name' => $name, 'words' => ['near', 'please'], 'isNew' => false]);
        $this->assertTrue($this->stopwords()->saveSet($edit), implode(' ', $edit->getFirstErrors()));
        $this->assertCount(2, (array)$this->stopwords()->getSet($name)?->words);
    }

    // The shipped set (BR-4) -----------------------------------------------------------------------

    public function testCommonEnIsCreatedWhenMissingAndNeverChangedWhenThere(): void
    {
        // TS-11 steps 1-2 through the service. Mutation-checked: an ensureShipped() that writes
        // over an existing common_en fails the 55-word assertion.
        $this->admin->stopwords->delete(Stopwords::COMMON_EN);

        $this->assertTrue($this->stopwords()->ensureShipped(true), 'a dry run says it would');
        $this->assertNull($this->stopwords()->getSet(Stopwords::COMMON_EN), 'and writes nothing');
        $this->assertTrue($this->stopwords()->ensureShipped());

        $shipped = $this->stopwords()->getSet(Stopwords::COMMON_EN);
        $this->assertNotNull($shipped);
        $this->assertSame('en', $shipped->locale);
        $this->assertCount(54, Stopwords::COMMON_EN_WORDS);
        $this->assertEqualsCanonicalizing(Stopwords::COMMON_EN_WORDS, $shipped->words);
        $this->assertSame([], $this->stopwords()->getPicks(), 'nothing picks it (BR-3)');

        $edited = new StopwordSet(['name' => Stopwords::COMMON_EN, 'locale' => 'en', 'words' => [...Stopwords::COMMON_EN_WORDS, 'please'], 'isNew' => false]);
        $this->assertTrue($this->stopwords()->saveSet($edited));
        $this->assertFalse($this->stopwords()->ensureShipped());
        $this->assertCount(55, (array)$this->stopwords()->getSet(Stopwords::COMMON_EN)?->words, 'an editor’s edit stands');
    }

    // Picks and deleting (BR-3, BR-5) --------------------------------------------------------------

    public function testPicksAreSavedForDeclaredCollectionsAndSetsOnTheServerOnly(): void
    {
        $set = $this->savedSet('words');

        $this->stopwords()->savePicks(['content' => $set]);
        $this->assertSame(['content' => $set], $this->stopwords()->getPicks());
        $this->assertSame($set, $this->stopwords()->getPick('content'));

        foreach ([['gone' => $set], ['content' => $this->prefix . 'nope']] as $refused) {
            try {
                $this->stopwords()->savePicks($refused);
                $this->fail('refused: ' . json_encode($refused));
            } catch (InvalidArgumentException) {
            }
        }

        $this->assertSame(['content' => $set], $this->stopwords()->getPicks(), 'a refusal saves nothing');

        $this->stopwords()->savePicks(['content' => '']);
        $this->assertSame([], $this->stopwords()->getPicks(), 'none is no row');
        $this->assertNull($this->stopwords()->getPick('content'));
    }

    public function testASetThisSitePicksCannotBeDeleted(): void
    {
        // TS-11 step 3 through the service.
        $set = $this->savedSet('words');
        $this->stopwords()->savePicks(['content' => $set]);

        try {
            $this->stopwords()->deleteSet($set);
            $this->fail('deleting a picked set is refused');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('content', $e->getMessage(), 'naming the collection');
        }

        $this->assertNotNull($this->stopwords()->getSet($set), 'the set is still there');

        // A pick kept for an undeclared collection does not hold the set (that collection's keys are never signed).
        Db::update(StopwordPickRecord::TABLE, ['collection' => 'gone'], ['collection' => 'content']);
        $this->stopwords()->deleteSet($set);
        $this->assertNull($this->stopwords()->getSet($set));
        $this->stopwords()->deleteSet($set);
        $this->addToAssertionCount(1); // a set already gone is not an error
    }

    public function testEachCollectionsPickReadsNoneSetOrMissing(): void
    {
        $this->useSettings($this->settings(['other' => [], 'third' => []]));
        $set = $this->savedSet('words');
        Db::insert(StopwordPickRecord::TABLE, ['collection' => 'other', 'stopwordSet' => $set]);
        Db::insert(StopwordPickRecord::TABLE, ['collection' => 'third', 'stopwordSet' => $this->prefix . 'gone']);

        $states = $this->stopwords()->states();

        $this->assertSame(Stopwords::STATE_NONE, $states['content']['state']);
        $this->assertSame(['state' => Stopwords::STATE_SET, 'set' => $set, 'message' => null], $states['other']);
        $this->assertSame(Stopwords::STATE_MISSING, $states['third']['state']);
        $this->assertSame('missing: every search on third fails until it is recreated or another set is picked', $states['third']['message']);
        $this->assertSame($states['third'], $this->stopwords()->state('third'), 'one collection reads the same');
        $this->assertSame($states['other'], $this->stopwords()->state('other'));
    }

    // Apply, setup and status (TS-11, TN-3) -------------------------------------------------------

    public function testApplyCreatesCommonEnFirstAndLeavesAnEditedOneAlone(): void
    {
        // TS-11 steps 1-2.
        $this->admin->stopwords->delete(Stopwords::COMMON_EN);

        $dry = $this->command('collections/apply', ['dryRun' => true]);
        $this->assertSame(ExitCode::OK, $dry['exit'], $dry['err']);
        $this->assertStringContainsString('Would create common_en with its 54 shipped words.', $dry['out']);
        $this->assertNull($this->stopwords()->getSet(Stopwords::COMMON_EN));

        $run = $this->command('collections/apply');
        $this->assertSame(ExitCode::OK, $run['exit'], $run['err']);
        $this->assertStringContainsString('Created common_en with its 54 shipped words.', $run['out']);
        $this->assertLessThan(strpos($run['out'], 'content:'), strpos($run['out'], 'Created common_en'), 'before the collections');
        $this->assertCount(54, (array)$this->stopwords()->getSet(Stopwords::COMMON_EN)?->words);
        $this->assertSame([], $this->stopwords()->getPicks());

        $this->admin->stopwords->put(['name' => Stopwords::COMMON_EN, 'locale' => 'en', 'stopwords' => [...Stopwords::COMMON_EN_WORDS, 'please']]);
        $again = $this->command('collections/apply');
        $this->assertSame(ExitCode::OK, $again['exit'], $again['err']);
        $this->assertStringNotContainsString('common_en', $again['out']);
        $this->assertCount(55, (array)$this->stopwords()->getSet(Stopwords::COMMON_EN)?->words, 'apply did not touch it');
    }

    public function testAMissingPickIsShoutedAboutAndFailsApplySetupAndStatus(): void
    {
        // TS-11 step 4, TN-3.
        $this->assertSame(ExitCode::OK, $this->command('collections/apply')['exit']);
        $set = $this->savedSet('words');
        $this->stopwords()->savePicks(['content' => $set]);

        $status = $this->command('collections/status');
        $this->assertSame(ExitCode::OK, $status['exit'], $status['err']);
        $this->assertStringContainsString("stopwords: $set", $status['out']);

        $this->admin->stopwords->delete($set);
        $message = 'missing: every search on content fails until it is recreated or another set is picked';

        $status = $this->command('collections/status');
        $this->assertSame(ExitCode::UNSPECIFIED_ERROR, $status['exit']);
        $this->assertStringContainsString("stopwords: $set $message", $status['err']);

        $apply = $this->command('collections/apply');
        $this->assertSame(ExitCode::UNSPECIFIED_ERROR, $apply['exit'], 'a deploy fails loudly');
        $this->assertStringContainsString("content: stopwords: $set $message", $apply['err']);

        $setup = $this->command('setup', ['skipSync' => true]);
        $this->assertSame(ExitCode::UNSPECIFIED_ERROR, $setup['exit']);
        $this->assertStringContainsString($message, $setup['err']);

        // The utility and the section's banner say the same.
        $row = Utility::variables()['collections'][0];
        $this->assertSame(Stopwords::STATE_MISSING, $row['pick']['state']);
        $this->assertSame($message, $row['pick']['message']);

        $banner = SectionController::banner([], $this->stopwords()->state('content'));
        $this->assertSame([['kind' => 'stopwords', 'state' => Stopwords::STATE_MISSING, 'text' => "The stopword set $set is $message."]], $banner['lines']);
        $this->assertFalse($banner['push'], 'Push now cannot fix it');
    }

    public function testAMissingCommonEnPickHealsAtApply(): void
    {
        // TS-11 step 5, TN-3.
        $this->stopwords()->savePicks(['content' => Stopwords::COMMON_EN]);
        $this->admin->stopwords->delete(Stopwords::COMMON_EN);
        $this->assertSame(Stopwords::STATE_MISSING, $this->stopwords()->state('content')['state']);

        $dry = $this->command('collections/apply', ['dryRun' => true]);
        $this->assertSame(ExitCode::OK, $dry['exit'], 'a dry run counts the set it would create: ' . $dry['err']);

        $run = $this->command('collections/apply');
        $this->assertSame(ExitCode::OK, $run['exit'], $run['err']);
        $this->assertStringContainsString('Created common_en', $run['out']);
        $this->assertSame(Stopwords::STATE_SET, $this->stopwords()->state('content')['state']);
    }

    public function testTheUtilitySaysWhetherCommonEnIsThere(): void
    {
        $this->assertTrue(Utility::variables()['stopwords']['shipped']);
        $this->assertSame(Stopwords::STATE_NONE, Utility::variables()['collections'][0]['pick']['state']);

        $this->admin->stopwords->delete(Stopwords::COMMON_EN);
        $this->assertFalse(Utility::variables()['stopwords']['shipped']);
    }

    // Helpers ------------------------------------------------------------------------------------------

    private function stopwords(): Stopwords
    {
        return $this->plugin->stopwords;
    }

    private function savedSet(string $name): string
    {
        $name = $this->prefix . $name;
        $set = new StopwordSet(['name' => $name, 'words' => ['the']]);
        $this->assertTrue($this->stopwords()->saveSet($set), implode(' ', $set->getFirstErrors()));

        return $name;
    }

    /**
     * Run a command through the plugin's console controller, capturing its output.
     *
     * @param array<int|string, mixed> $params
     * @return array{exit: int, out: string, err: string}
     */
    private function command(string $route, array $params = []): array
    {
        $created = $this->plugin->createController($route);
        $this->assertIsArray($created, "no command $route");
        [$controller, $action] = $created;
        $this->assertInstanceOf(Controller::class, $controller);

        $out = '';
        $err = '';
        /** @var Controller $stub */
        $stub = Stub::construct($controller::class, [$controller->id, $this->plugin], [
            'stdout' => function(string $string) use (&$out): int {
                $out .= $string;

                return strlen($string);
            },
            'stderr' => function(string $string) use (&$err): int {
                $err .= $string;

                return strlen($string);
            },
        ]);
        $stub->interactive = false;
        $exit = $stub->runAction($action, $params);

        return ['exit' => (int)$exit, 'out' => $out, 'err' => $err];
    }

    /**
     * @param array<string, array<string, mixed>> $more Further collections, declared beside content.
     */
    private function settings(array $more = []): Settings
    {
        return new Settings([
            'host' => (string)getenv('TYPESENSE_TEST_HOST'),
            'port' => (string)getenv('TYPESENSE_TEST_PORT'),
            'protocol' => (string)getenv('TYPESENSE_TEST_PROTOCOL'),
            'apiKey' => (string)getenv('TYPESENSE_TEST_API_KEY'),
            'collectionPrefix' => $this->prefix,
            'collections' => ['content' => []] + $more,
            'sources' => [['handle' => $this->section->handle, 'collection' => 'content', 'formatter' => DocumentFormatter::class]],
        ]);
    }

    private function useSettings(Settings $settings): void
    {
        $this->plugin->targets->setSettings($settings);
        $this->plugin->client->setClient($this->plugin->client->createClient($settings, 0));
    }

    private function createSection(): Section
    {
        $handle = 'words' . substr($this->prefix, 2, 8);
        $entryType = new EntryType(['name' => 'Words', 'handle' => $handle . 'Type']);
        $layout = new FieldLayout(['type' => Entry::class]);
        $layout->setTabs([new FieldLayoutTab(['name' => 'Content', 'layout' => $layout, 'elements' => [new EntryTitleField()]])]);
        $entryType->setFieldLayout($layout);
        $this->assertTrue(Craft::$app->getEntries()->saveEntryType($entryType), implode(' ', $entryType->getFirstErrors()));

        $section = new Section([
            'name' => 'Words',
            'handle' => $handle,
            'type' => Section::TYPE_CHANNEL,
            'siteSettings' => [new Section_SiteSettings([
                'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
                'enabledByDefault' => true,
                'hasUrls' => true,
                'uriFormat' => 'words/{slug}',
                'template' => '_entry',
            ])],
        ]);
        $section->setEntryTypes([$entryType]);
        $this->assertTrue(Craft::$app->getEntries()->saveSection($section), implode(' ', $section->getFirstErrors()));

        return $section;
    }
}

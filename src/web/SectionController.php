<?php

namespace webdna\typesensesync\web;

use Craft;
use craft\web\Controller;
use Throwable;
use webdna\typesensesync\models\Rule;
use webdna\typesensesync\models\SynonymGroup;
use webdna\typesensesync\services\Rules;
use webdna\typesensesync\services\Stopwords;
use webdna\typesensesync\TypesenseSync;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * What the Typesense section's controllers (rules, synonyms, insights) share: who may ask, which collection is meant, and
 * how a write goes live.
 *
 * Every request is CP-only and needs its action's own permission (BR-13, BR-20): *Manage
 * Typesense rules* unless the controller says otherwise in `permissions()`; without one of them
 * the request is answered 403 before the action runs. Every action but the GET screens is POST and CSRF-checked. Only
 * declared collections are reachable, so rows kept for an undeclared one are neither shown nor
 * edited here (BR-21).
 *
 * A write saves the row(s) first and then pushes the collection's whole sets; a failed push keeps
 * the save, says "not live yet" and queues a retry (BR-4). A screen reads Typesense only for the
 * state, never for the rows, so an unreachable cluster never blocks editing (BR-19).
 *
 * Lives outside `controllers/` so it is never itself a route.
 *
 * @since 1.1.0
 */
abstract class SectionController extends Controller
{
    /**
     * The actions that render a screen; every other one is POST only.
     */
    protected const SCREENS = ['collections', 'collection', 'index', 'edit'];

    /**
     * The Insights tab's key beside `Rules::KINDS` in a tab URL and the layout's tabs.
     *
     * @since 1.2.0
     */
    public const TAB_INSIGHTS = 'insights';

    protected array|int|bool $allowAnonymous = self::ALLOW_ANONYMOUS_NEVER;

    /**
     * One of `Rules::KINDS`, or `TAB_INSIGHTS`: the tab this controller's screens sit under; the
     * Stopwords screen, which belongs to no collection, says `stopwords`.
     */
    abstract protected function kind(): string;

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requireCpRequest();
        $this->requireAnyPermission($this->permissions($action->id));

        if (!in_array($action->id, static::SCREENS, true)) {
            $this->requirePostRequest();
        }

        return true;
    }

    /**
     * The permissions that open an action, any one of them enough (BR-20). Every action of the
     * rules and synonyms needs *Manage Typesense rules*; a controller widens one
     * action by overriding this, never by skipping the check.
     *
     * @return list<string>
     * @since 1.2.0
     */
    protected function permissions(string $actionId): array
    {
        return [TypesenseSync::PERMISSION_RULES];
    }

    /**
     * 403 unless the user holds one of the permissions, as Craft's `requirePermission()` answers
     * for one, with Yii's translated message (every exception message is translated).
     *
     * @param list<string> $permissions
     * @throws ForbiddenHttpException
     */
    protected function requireAnyPermission(array $permissions): void
    {
        if (!TypesenseSync::canAny(Craft::$app->getUser(), $permissions)) {
            throw new ForbiddenHttpException(Craft::t('yii', 'You are not allowed to perform this action.'));
        }
    }

    /**
     * Whether the signed-in user may manage rules, synonyms and stopwords: their screens and the
     * Add buttons show only then (BR-20).
     *
     * @since 1.2.0
     */
    protected static function canManageRules(): bool
    {
        return Craft::$app->getUser()->checkPermission(TypesenseSync::PERMISSION_RULES);
    }

    /**
     * The tab a collection opens on: Rules for someone who manages them, as since 1.1, and
     * Insights for someone who may only view those (BR-20).
     *
     * @since 1.2.0
     */
    protected static function landingTab(): string
    {
        return self::canManageRules() ? Rules::KIND_RULES : self::TAB_INSIGHTS;
    }

    /**
     * A new-row form's prefill from the query string (BR-19): the trimmed text, cut to the 255
     * characters a search term holds, or null when absent, blank or not text. Visitors typed it,
     * so it only ever becomes a field's value, escaped (BR-21).
     *
     * @since 1.2.0
     */
    protected function prefill(string $name): ?string
    {
        $value = $this->request->getQueryParam($name);

        if (!is_string($value) || ($value = trim($value)) === '') {
            return null;
        }

        return mb_substr($value, 0, 255);
    }

    /**
     * Delete one row, then push.
     */
    public function actionDelete(): ?Response
    {
        $row = $this->requireRow((int)$this->request->getRequiredBodyParam('id'));

        if (($refusal = $this->refuseUnconfigured()) !== null) {
            return $refusal;
        }

        if (!self::plugin()->rules->deleteRow($this->kind(), (int)$row->id)) {
            return $this->asFailure(Craft::t('typesense-sync', 'Could not delete it.'));
        }

        return $this->goLive($row->collection, match ($this->kind()) {
            Rules::KIND_RULES => Craft::t('typesense-sync', 'Rule deleted.'),
            default => Craft::t('typesense-sync', 'Synonym group deleted.'),
        });
    }

    /**
     * Put a collection's rows in the order given, then push. Takes `ids` as a list or as the JSON
     * Craft's admin table posts; the table posts no `collection`, so without one it is the first
     * row's.
     */
    public function actionReorder(): ?Response
    {
        $ids = $this->request->getRequiredBodyParam('ids');
        $ids = is_string($ids) ? json_decode($ids, true) : $ids;

        if (!is_array($ids)) {
            throw new BadRequestHttpException(Craft::t('typesense-sync', 'The new order could not be read.'));
        }

        $ids = array_map('intval', array_values(array_filter($ids, 'is_numeric')));
        $collection = $this->request->getBodyParam('collection');
        $collection = $collection !== null || $ids === []
            ? $this->requireCollection((string)$collection)
            : $this->requireRow($ids[0])->collection;

        if (($refusal = $this->refuseUnconfigured()) !== null) {
            return $refusal;
        }

        self::plugin()->rules->reorder($this->kind(), $collection, $ids);

        return $this->goLive($collection, Craft::t('typesense-sync', 'New order saved.'));
    }

    /**
     * Switch rows on or off, then push once. Takes one `id`, or the `ids` of the admin table's
     * Status action, all in one collection; flips one row unless `enabled` is posted.
     */
    public function actionToggle(): ?Response
    {
        $ids = $this->request->getBodyParam('ids');
        $rows = array_map(
            fn(mixed $id) => $this->requireRow((int)$id),
            is_array($ids) ? array_values(array_filter($ids, 'is_numeric')) : [$this->request->getRequiredBodyParam('id')],
        );

        if ($rows === [] || count(array_unique(array_map(fn(Rule|SynonymGroup $row) => $row->collection, $rows))) > 1) {
            throw new BadRequestHttpException(Craft::t('typesense-sync', 'Choose rows from one collection.'));
        }

        if (($refusal = $this->refuseUnconfigured()) !== null) {
            return $refusal;
        }

        $enabled = $this->request->getBodyParam('enabled');
        $rules = self::plugin()->rules;

        foreach ($rows as $row) {
            $row->enabled = $enabled === null || $enabled === '' ? !$row->enabled : (bool)$enabled;
            $saved = $row instanceof Rule ? $rules->saveRule($row) : $rules->saveSynonymGroup($row);

            if (!$saved) {
                return $this->asFailure(implode(' ', $row->getFirstErrors()) ?: Craft::t('typesense-sync', 'Could not save it.'));
            }
        }

        return $this->goLive($rows[0]->collection, $rows[0]->enabled
            ? Craft::t('typesense-sync', 'Switched on.')
            : Craft::t('typesense-sync', 'Switched off.'), ['enabled' => $rows[0]->enabled]);
    }

    /**
     * Push the collection's sets after a write (BR-4): "saved" when they are live, "saved, not
     * live yet" with the reason when the push failed and a retry is queued. The write stands
     * either way.
     *
     * @param array<string, mixed> $data
     */
    protected function goLive(string $collection, string $message, array $data = [], ?string $redirect = null): ?Response
    {
        $reason = self::plugin()->rules->pushOrQueue($collection);
        $data['live'] = $reason === null;

        if ($reason === null) {
            return $this->asSuccess($message, $data, $redirect);
        }

        $message = Craft::t('typesense-sync', 'Saved, not live yet: {reason}', ['reason' => $reason]);

        // A page post's success flash is always styled as success, so the warning is a fail flash.
        if (!$this->request->getAcceptsJson()) {
            $this->setFailFlash($message);

            return $redirect !== null ? $this->redirect($redirect) : $this->redirectToPostedUrl();
        }

        return $this->asSuccess($message, $data, $redirect, [
            'notificationSettings' => ['type' => 'error'],
        ]);
    }

    /**
     * The handle, when it names a declared collection; 404 otherwise, which also hides one whose
     * rows are orphaned (BR-21).
     *
     * @throws NotFoundHttpException
     */
    protected function requireCollection(string $handle): string
    {
        if (self::plugin()->targets->getSettings()->getCollectionConfig($handle) === null) {
            throw new NotFoundHttpException(Craft::t('typesense-sync', 'No collection “{collection}” is declared in config/typesense-sync.php.', ['collection' => $handle]));
        }

        return $handle;
    }

    /**
     * A row of this controller's kind in a declared collection.
     *
     * @throws NotFoundHttpException
     */
    protected function requireRow(int $id): Rule|SynonymGroup
    {
        $rules = self::plugin()->rules;
        $row = match ($this->kind()) {
            Rules::KIND_RULES => $rules->getRuleById($id),
            Rules::KIND_SYNONYMS => $rules->getSynonymGroupById($id),
            default => null,
        };

        if ($row === null) {
            throw new NotFoundHttpException(Craft::t('typesense-sync', 'Nothing exists with the ID {id}.', ['id' => $id]));
        }

        $this->requireCollection($row->collection);

        return $row;
    }

    /**
     * A write while the connection is not configured is refused: there is nothing to push to,
     * and the section itself shows the unconfigured message (BR-19).
     */
    protected function refuseUnconfigured(): ?Response
    {
        return self::plugin()->targets->getSettings()->isConfigured()
            ? null
            : $this->asFailure(Craft::t('typesense-sync', 'Typesense Sync is not connected. Enter the server details in its settings.'));
    }

    /**
     * The section's message while the connection is not configured (BR-19).
     */
    protected function renderUnconfigured(): Response
    {
        return $this->renderTemplate('typesense-sync/_section/unconfigured.twig', [
            'settingsUrl' => 'settings/plugins/' . TypesenseSync::HANDLE,
        ]);
    }

    /**
     * Everything a collection's tab shows around its rows: the declared collections for the
     * switcher, and the state of both sets and the stopword pick for the banner. The state is the
     * only thing read from Typesense, and a failure to read it is a state, never an error (BR-19).
     * Without `$withState` nothing is read from Typesense and there is no banner: Insights shows
     * no set state.
     *
     * @return array<string, mixed>
     */
    protected function tabVariables(string $collection, bool $withState = true): array
    {
        $rules = self::plugin()->rules;
        $pick = null;

        if ($withState) {
            try {
                $pick = self::plugin()->stopwords->state($collection);
            } catch (Throwable $e) {
                // Unreachable: the sets' own state says so, once.
                Craft::warning(sprintf('Could not read the stopword pick of "%s": %s', $collection, $e->getMessage()), TypesenseSync::HANDLE);
            }
        }

        try {
            $state = $withState ? $rules->state($collection) : [];
        } catch (Throwable $e) {
            Craft::warning(sprintf('Could not read the rule state of "%s": %s', $collection, $e->getMessage()), TypesenseSync::HANDLE);
            $state = array_fill_keys(Rules::KINDS, [
                'state' => Rules::STATE_UNKNOWN,
                'name' => '',
                'exists' => false,
                'linked' => false,
                'differs' => 0,
                'message' => $e->getMessage(),
            ]);
        }

        return [
            'collection' => $collection,
            'collections' => array_keys(self::plugin()->targets->getSettings()->getCollectionConfigs()),
            'kind' => $this->kind(),
            'canManageRules' => self::canManageRules(),
            'state' => $state,
            'banner' => self::banner($state, $pick),
            'pick' => $pick,
            'sectionUri' => TypesenseSync::SECTION_URI,
        ];
    }

    /**
     * The state banner's lines (§4 States), nothing while both sets are in step and the stopword
     * pick, if any, is on the server. `push` is whether *Push now* can help: never while Typesense
     * cannot be asked, and never for a missing pick, which only recreating the set or picking
     * another fixes (insights BR-5).
     *
     * @param array<string, array{state: string, exists: bool, linked: bool, differs: int, message: ?string}> $state
     * @param array{state: string, set: ?string, message: ?string}|null $pick The collection's stopword pick, from `Stopwords::state()`.
     * @return array{lines: list<array{kind: string, state: string, text: string}>, push: bool}
     */
    public static function banner(array $state, ?array $pick = null): array
    {
        $lines = [];
        $unknown = array_filter($state, fn(array $row) => $row['state'] === Rules::STATE_UNKNOWN);

        // The same failure for both sets is one line, not two.
        if ($unknown !== [] && count(array_unique(array_map(fn(array $row) => (string)$row['message'], $unknown))) === 1) {
            $lines[] = ['kind' => '', 'state' => Rules::STATE_UNKNOWN, 'text' => Craft::t('typesense-sync', 'Can’t check whether search is up to date — Typesense is unreachable: {message}', [
                'message' => (string)reset($unknown)['message'],
            ])];
            $state = array_diff_key($state, $unknown);
        }

        foreach ($state as $kind => $row) {
            $what = $kind === Rules::KIND_RULES ? Craft::t('typesense-sync', 'Rules') : Craft::t('typesense-sync', 'Synonyms');
            $text = match ($row['state']) {
                Rules::STATE_UNKNOWN => Craft::t('typesense-sync', 'Can’t check {what} — Typesense is unreachable: {message}', ['what' => mb_strtolower($what), 'message' => (string)$row['message']]),
                Rules::STATE_NOT_LIVE => Craft::t('typesense-sync', '{what} are saved but not live yet ({reason}). They go live on the next save, or now with Push now.', ['what' => $what, 'reason' => Rules::describeState($row)]),
                Rules::STATE_OUT_OF_STEP => Craft::t('typesense-sync', '{what} are out of step: {reason} from what Craft holds, usually after an edit in the Typesense dashboard. The next save, or Push now, puts Craft’s version back.', ['what' => $what, 'reason' => Rules::describeState($row)]),
                default => null,
            };

            if ($text !== null) {
                $lines[] = ['kind' => (string)$kind, 'state' => $row['state'], 'text' => $text];
            }
        }

        if (($pick['state'] ?? null) === Stopwords::STATE_MISSING) {
            $lines[] = ['kind' => 'stopwords', 'state' => Stopwords::STATE_MISSING, 'text' => Craft::t('typesense-sync', 'The stopword set {set} is {message}.', [
                'set' => (string)$pick['set'],
                'message' => (string)$pick['message'],
            ])];
        }

        return [
            'lines' => $lines,
            'push' => array_filter($lines, fn(array $line) => !in_array($line['state'], [Rules::STATE_UNKNOWN, Stopwords::STATE_MISSING], true)) !== [],
        ];
    }

    protected static function plugin(): TypesenseSync
    {
        $plugin = TypesenseSync::getInstance();
        assert($plugin !== null);

        return $plugin;
    }
}

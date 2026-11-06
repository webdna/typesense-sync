<?php

namespace webdna\typesensesync\controllers;

use Craft;
use craft\helpers\UrlHelper;
use InvalidArgumentException;
use Throwable;
use Typesense\Exceptions\ObjectUnprocessable;
use Typesense\Exceptions\RequestMalformed;
use webdna\typesensesync\errors\SyncException;
use webdna\typesensesync\models\StopwordSet;
use webdna\typesensesync\services\Stopwords;
use webdna\typesensesync\TypesenseSync;
use webdna\typesensesync\web\SectionController;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * The Stopwords screen, `admin/typesense/stopwords` (insights spec 1.1): every stopword set on the
 * Typesense server, whoever made it, with create, edit and delete, and each declared collection's
 * pick (BR-1 to BR-5).
 *
 * A set is the server's and shared by every site and environment using it, so a save writes it
 * there straight away and nothing is kept in Craft or queued; an unreachable server saves nothing
 * and the form keeps what was typed (BR-1). Picks are Craft's own (BR-3). Every action needs
 * *Manage Typesense rules* (BR-20). The screen belongs to no collection, so the section's row
 * actions it inherits, reorder and toggle, answer 404.
 *
 * @since 1.2.0
 */
class StopwordsController extends SectionController
{
    public const KIND = 'stopwords';

    /**
     * The screen's address under the section (BR-26: its URL rules come before the collection's).
     */
    public const URI = TypesenseSync::SECTION_URI . '/stopwords';

    protected function kind(): string
    {
        return self::KIND;
    }

    /**
     * Every set on the server and each declared collection's pick. When the server cannot be
     * asked, the notice stands in place of both (TS-3 step 2).
     */
    public function actionIndex(): Response
    {
        if (!self::plugin()->targets->getSettings()->isConfigured()) {
            return $this->renderUnconfigured();
        }

        $stopwords = self::plugin()->stopwords;

        try {
            $sets = $stopwords->getSets();
        } catch (SyncException $e) {
            return $this->renderUnreachable($e);
        }

        $picks = $stopwords->getPicks();
        $states = $stopwords->states($sets);
        $usedBy = [];

        foreach ($states as $collection => $state) {
            if ($state['set'] !== null) {
                $usedBy[$state['set']][] = $collection;
            }
        }

        return $this->renderTemplate('typesense-sync/stopwords/_index.twig', [
            'sets' => $sets,
            'tableData' => array_values(array_map(fn(StopwordSet $set) => [
                // The admin table posts `id` to delete; a set's id is its name.
                'id' => $set->name,
                'title' => $set->name,
                'url' => self::editUrl($set->name),
                'locale' => $set->locale,
                'words' => count($set->words),
                'usedBy' => implode(', ', $usedBy[$set->name] ?? []),
            ], $sets)),
            'states' => $states,
            'picks' => $picks,
            'setOptions' => array_keys($sets),
            'commonEn' => Stopwords::COMMON_EN,
        ] + $this->screenVariables());
    }

    /**
     * New set, or edit one by name. A refused or failed save comes back here with its `set` and
     * the text the editor typed (`wordsText`).
     *
     * @throws NotFoundHttpException when the server has no set of that name.
     */
    public function actionEdit(?string $name = null, ?StopwordSet $set = null, ?string $wordsText = null): Response
    {
        if (!self::plugin()->targets->getSettings()->isConfigured()) {
            return $this->renderUnconfigured();
        }

        if ($set === null) {
            if ($name === null) {
                $set = new StopwordSet();
            } else {
                try {
                    $set = self::plugin()->stopwords->getSet($name);
                } catch (SyncException $e) {
                    return $this->renderUnreachable($e);
                }

                if ($set === null) {
                    throw new NotFoundHttpException(Craft::t('typesense-sync', 'There is no stopword set named {name} on the server.', ['name' => $name]));
                }
            }
        }

        $stopwords = self::plugin()->stopwords;
        // The server reads a set back in its own order, not as typed, so the form lists the words
        // alphabetically, as an export does (BR-6).
        $words = $set->words;
        sort($words, SORT_STRING);

        return $this->renderTemplate('typesense-sync/stopwords/_edit.twig', [
            'set' => $set,
            // What was typed, when the save was refused; else the words one per line. Twig escapes
            // it into the textarea, so a word cannot close the element (BR-21, TN-10).
            'wordsText' => $wordsText ?? implode("\n", $words),
            'wordCount' => count($set->words),
            'maxWords' => StopwordSet::MAX_WORDS,
            'usedBy' => $set->isNew ? [] : $stopwords->pickedBy($set->name),
            'deleteConfirm' => self::deleteConfirmation($set->name),
        ] + $this->screenVariables());
    }

    /**
     * Create or replace a set on the server (BR-1, BR-2). The textarea's words are split here,
     * per the set's locale: assigned whole to the model, a string would become one word.
     */
    public function actionSave(): ?Response
    {
        if (($refusal = $this->refuseUnconfigured()) !== null) {
            return $refusal;
        }

        $isNew = !$this->request->getBodyParam('existing');
        $name = trim((string)$this->request->getBodyParam($isNew ? 'name' : 'existing', ''));
        $locale = trim((string)$this->request->getBodyParam('locale', ''));
        $posted = $this->request->getBodyParam('words', '');
        $wordsText = is_array($posted) ? implode("\n", array_map('strval', $posted)) : (string)$posted;

        $set = new StopwordSet([
            'name' => $name,
            'locale' => $locale,
            'words' => StopwordSet::normaliseWords($wordsText, $locale),
            'isNew' => $isNew,
        ]);

        try {
            $saved = self::plugin()->stopwords->saveSet($set);
        } catch (SyncException $e) {
            return $this->asModelFailure($set, self::failureMessage($e), 'set', [], ['wordsText' => $wordsText]);
        }

        if (!$saved) {
            return $this->asModelFailure($set, Craft::t('typesense-sync', 'Couldn’t save the stopword set.'), 'set', [], ['wordsText' => $wordsText]);
        }

        return $this->asSuccess(
            Craft::t('typesense-sync', 'Stopword set {name} saved. It is live wherever it is picked.', ['name' => $set->name]),
            ['name' => $set->name, 'locale' => $set->locale, 'words' => $set->words],
            UrlHelper::cpUrl(self::URI),
        );
    }

    /**
     * Delete a set from the server: refused while a collection here picks it, naming them (BR-5).
     * The admin table posts the set's name as `id`.
     */
    public function actionDelete(): ?Response
    {
        if (($refusal = $this->refuseUnconfigured()) !== null) {
            return $refusal;
        }

        $name = trim((string)($this->request->getBodyParam('name') ?? $this->request->getRequiredBodyParam('id')));

        try {
            self::plugin()->stopwords->deleteSet($name);
        } catch (InvalidArgumentException $e) {
            return $this->asFailure($e->getMessage());
        } catch (SyncException $e) {
            return $this->asFailure(Craft::t('typesense-sync', 'Typesense could not be reached. Nothing was deleted.'));
        }

        return $this->asSuccess(Craft::t('typesense-sync', 'Stopword set {name} deleted.', ['name' => $name]), [], UrlHelper::cpUrl(self::URI));
    }

    /**
     * Save each declared collection's pick, a set's name or '' for none (BR-3). Only the picks that
     * changed are saved, so a pick whose set has gone missing stays as it is until the editor picks
     * again. While the server cannot be asked, the picks are saved unchecked, since they are
     * Craft's, and the flash says so (TS-3 step 3).
     */
    public function actionSavePicks(): ?Response
    {
        if (($refusal = $this->refuseUnconfigured()) !== null) {
            return $refusal;
        }

        $posted = $this->request->getBodyParam('picks', []);
        $stopwords = self::plugin()->stopwords;
        $current = $stopwords->getPicks();
        $changed = [];

        foreach (is_array($posted) ? $posted : [] as $collection => $set) {
            $set = is_string($set) ? trim($set) : '';

            if ($set !== ($current[(string)$collection] ?? '')) {
                $changed[(string)$collection] = $set === '' ? null : $set;
            }
        }

        try {
            $stopwords->savePicks($changed);
        } catch (InvalidArgumentException $e) {
            return $this->asFailure($e->getMessage());
        } catch (SyncException $e) {
            try {
                $stopwords->savePicks($changed, false);
            } catch (InvalidArgumentException $e) {
                return $this->asFailure($e->getMessage());
            }

            $message = Craft::t('typesense-sync', 'Picks saved, but the sets could not be checked: Typesense could not be reached.');

            if (!$this->request->getAcceptsJson()) {
                // A page post's success flash is always styled as success, so the warning is a fail flash.
                $this->setFailFlash($message);

                return $this->redirect(UrlHelper::cpUrl(self::URI));
            }

            return $this->asSuccess($message, ['checked' => false], UrlHelper::cpUrl(self::URI), ['type' => 'error']);
        }

        return $this->asSuccess(Craft::t('typesense-sync', 'Picks saved. Each takes effect on the next search.'), ['checked' => true], UrlHelper::cpUrl(self::URI));
    }

    /**
     * A set has no order (inherited, 404).
     */
    public function actionReorder(): ?Response
    {
        throw new NotFoundHttpException();
    }

    /**
     * A set has no switch (inherited, 404).
     */
    public function actionToggle(): ?Response
    {
        throw new NotFoundHttpException();
    }

    /**
     * A set's edit screen. Its name is the server's, as typed, so it is encoded into the path whole
     * where Craft writes the path as a path; where it writes it into `?p=`, Craft encodes it itself.
     */
    public static function editUrl(string $name): string
    {
        $inPath = Craft::$app->getConfig()->getGeneral()->omitScriptNameInUrls;

        return UrlHelper::cpUrl(self::URI . '/edit/' . ($inPath ? rawurlencode($name) : $name));
    }

    /**
     * The delete confirmation for any set: other sites using the server may pick it (BR-5).
     */
    public static function deleteConfirmation(string $name): string
    {
        return Craft::t('typesense-sync', 'Delete the stopword set {name}? It is deleted from the Typesense server, for every site and environment using it, and any that picks it will find nothing until it picks another.', ['name' => $name]);
    }

    /**
     * What every screen here needs beside its own variables.
     *
     * @return array<string, mixed>
     */
    private function screenVariables(): array
    {
        return [
            'sectionUri' => TypesenseSync::SECTION_URI,
            'stopwordsUri' => self::URI,
            'collections' => array_keys(self::plugin()->targets->getSettings()->getCollectionConfigs()),
        ];
    }

    private function renderUnreachable(Throwable $e): Response
    {
        Craft::warning(sprintf('The Stopwords screen could not read the server: %s', $e->getMessage()), TypesenseSync::HANDLE);

        return $this->renderTemplate('typesense-sync/stopwords/_index.twig', [
            'unreachable' => true,
            'sets' => [],
            'tableData' => [],
            'states' => [],
            'picks' => [],
            'setOptions' => [],
            'commonEn' => Stopwords::COMMON_EN,
        ] + $this->screenVariables());
    }

    /**
     * BR-1: nothing was saved, and why. A refusal from the server is said as one; anything else
     * means it could not be reached.
     */
    private static function failureMessage(SyncException $e): string
    {
        $previous = $e->getPrevious();

        if ($previous instanceof RequestMalformed || $previous instanceof ObjectUnprocessable) {
            return Craft::t('typesense-sync', 'Typesense refused the set. Nothing was saved: {message}', ['message' => $previous->getMessage()]);
        }

        return Craft::t('typesense-sync', 'Typesense could not be reached. Nothing was saved.');
    }
}

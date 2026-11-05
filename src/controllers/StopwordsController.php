<?php

namespace webdna\typesensesync\controllers;

use Craft;
use Throwable;
use webdna\typesensesync\models\Stopword;
use webdna\typesensesync\services\Rules;
use webdna\typesensesync\web\SectionController;
use yii\db\IntegrityException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * A collection's Stopwords tab and its two actions: add words, one per line, and delete one
 * (insights spec BR-1, BR-2). Every change pushes the whole stopwords set, as rules and synonyms
 * do.
 *
 * @since 1.2.0
 */
class StopwordsController extends SectionController
{
    protected function kind(): string
    {
        return Rules::KIND_STOPWORDS;
    }

    /**
     * A collection's Stopwords tab, from Craft's rows whatever Typesense's state. A refused add
     * comes back here with what was typed (`words`) and why (`errors`).
     *
     * @param string[] $errors
     */
    public function actionIndex(string $collection, ?string $words = null, array $errors = []): Response
    {
        if (!self::plugin()->targets->getSettings()->isConfigured()) {
            return $this->renderUnconfigured();
        }

        $collection = $this->requireCollection($collection);

        return $this->renderTemplate('typesense-sync/stopwords/_index.twig', [
            'words' => $words,
            'errors' => $errors,
            'tableData' => array_map(fn(Stopword $stopword) => [
                'id' => $stopword->id,
                'title' => $stopword->word,
            ], self::plugin()->rules->getStopwords($collection)),
            'maxWords' => Stopword::MAX_WORDS,
        ] + $this->tabVariables($collection));
    }

    /**
     * Add the posted words (`words`, one per line, or a list), then push (BR-1). All or nothing:
     * one refused word (BR-2) saves none of them, and the form comes back with every reason.
     * Blank lines are skipped and a word typed twice is added once.
     *
     * Two editors adding the same word at once both pass validation; the table's unique key
     * refuses the second, which is told the word is already a stopword (TN-15).
     */
    public function actionSave(): ?Response
    {
        $collection = $this->requireCollection((string)$this->request->getRequiredBodyParam('collection'));

        if (($refusal = $this->refuseUnconfigured()) !== null) {
            return $refusal;
        }

        $posted = $this->request->getBodyParam('words', '');
        $lines = is_array($posted) ? array_map('strval', $posted) : (preg_split('/\R/', (string)$posted) ?: []);
        $words = array_values(array_unique(array_filter(array_map([Stopword::class, 'normalise'], $lines), fn(string $word) => $word !== '')));

        if ($words === []) {
            return $this->refuse(Craft::t('typesense-sync', 'Enter at least one word.'), [], $posted);
        }

        $rules = self::plugin()->rules;
        $errors = [];
        $transaction = Craft::$app->getDb()->beginTransaction();

        try {
            foreach ($words as $word) {
                $stopword = new Stopword(['collection' => $collection, 'word' => $word]);

                try {
                    // Saved in turn inside the transaction, so the limit counts the words before it.
                    if (!$rules->saveStopword($stopword)) {
                        $errors[] = self::describe($word, $stopword->getFirstError('word') ?? $stopword->getFirstError('collection') ?? '');
                    }
                } catch (IntegrityException) {
                    // TN-15: another editor's save of the same word landed first. MySQL leaves the
                    // transaction usable; the rollback below undoes the rest either way.
                    $errors[] = Craft::t('typesense-sync', '“{word}” is already a stopword.', ['word' => $word]);
                }
            }

            if ($errors !== []) {
                $transaction->rollBack();

                return $this->refuse(Craft::t('typesense-sync', 'Couldn’t add the stopwords.'), array_values(array_unique($errors)), $posted);
            }

            $transaction->commit();
        } catch (Throwable $e) {
            if ($transaction->getIsActive()) {
                $transaction->rollBack();
            }

            throw $e;
        }

        return $this->goLive(
            $collection,
            count($words) === 1 ? Craft::t('typesense-sync', 'Stopword added.') : Craft::t('typesense-sync', 'Stopwords added.'),
            ['words' => $words],
            RulesController::tabUrl($collection, Rules::KIND_STOPWORDS),
        );
    }

    /**
     * Stopwords have no order.
     */
    public function actionReorder(): ?Response
    {
        throw new NotFoundHttpException();
    }

    /**
     * Stopwords cannot be switched off, only deleted (§4).
     */
    public function actionToggle(): ?Response
    {
        throw new NotFoundHttpException();
    }

    /**
     * A refused add: the form again with what was typed, or JSON with the reasons.
     *
     * @param string[] $errors
     */
    private function refuse(string $message, array $errors, mixed $posted): ?Response
    {
        return $this->asFailure($message, ['errors' => ['words' => $errors]], [
            'words' => is_array($posted) ? implode("\n", array_map('strval', $posted)) : (string)$posted,
            'errors' => $errors,
        ]);
    }

    /**
     * A model error, named with its word. The duplicate message names it already, and the limit
     * is the collection's, so it is said once however many words it refuses.
     */
    private static function describe(string $word, string $error): string
    {
        $unnamed = [
            Craft::t('typesense-sync', '“{word}” is already a stopword.', ['word' => $word]),
            Craft::t('typesense-sync', 'A collection can have at most {max} stopwords.', ['max' => Stopword::MAX_WORDS]),
        ];

        return in_array($error, $unnamed, true) ? $error : sprintf('“%s”: %s', $word, $error);
    }
}

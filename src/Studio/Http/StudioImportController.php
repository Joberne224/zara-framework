<?php

declare(strict_types=1);

namespace Zara\Studio\Http;

use Zara\Core\Config\Env;
use Zara\Core\Files\Interfaces\FileInterface;
use Zara\Core\Http\Interfaces\CsrfTokenManagerInterface;
use Zara\Core\Http\Interfaces\RequestInterface;
use Zara\Core\Http\Interfaces\ResponseInterface;
use Zara\Core\Http\Interfaces\SessionInterface;
use Zara\Core\Http\ParameterBag;
use Zara\Core\Http\RedirectResponse;
use Zara\Core\Routing\Interfaces\RouterInterface;
use Zara\Database\Exceptions\QueryException;
use Zara\Database\Exceptions\TransactionException;
use Zara\Database\Instrumentation\TransactionObserverAwareInterface;
use Zara\Studio\Database\StudioConnectionManager;
use Zara\Studio\Editing\SqlScriptImporter;
use Zara\Studio\Editing\TabularDataImporter;
use Zara\Studio\Exception\InvalidBrowseRequestException;
use Zara\Studio\Exception\StudioException;
use Zara\Studio\Performance\ImportPerformanceReport;
use Zara\Studio\Performance\ImportPerformanceTracker;
use Zara\Studio\Performance\ImportTransactionObserver;
use Zara\View\Interfaces\ViewInterface;

final class StudioImportController
{
    use StudioControllerSupport;

    private const IMPORT_HISTORY_KEY = 'studio.import.history';
    private const IMPORT_HISTORY_LIMIT = 20;

    public function __construct(
        private readonly StudioGate $gate,
        private readonly StudioConnectionManager $connections,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly SessionInterface $session,
        private readonly RouterInterface $router,
        private readonly ViewInterface $view,
    ) {
    }

    public function importData(string $table, RequestInterface $request): ResponseInterface
    {
        $this->gate->assertAnyPermission(['database.data.write', 'database.query']);
        $this->assertCsrfToken($request);
        if (!$this->connections->hasProfile()) {
            return new RedirectResponse($this->router->route('studio.connections'));
        }

        $post = $request->getPostParams();
        $pending = $this->session->get('studio.import.preview');
        if ($post->getString('stage') === 'undo') {
            return $this->undoImport($table, $post);
        }
        if ($post->getString('stage') === 'import' && is_array($pending) && ($pending['kind'] ?? '') === 'sql') {
            return $this->importSql($table, $post);
        }
        if ($post->getString('stage') === 'import') {
            return $this->importRows($table, $pending, $post);
        }

        return $this->previewImport($table, $request, $post);
    }

    private function undoImport(string $table, ParameterBag $post): ResponseInterface
    {
        $this->gate->assertPermission('database.data.write');
        $info = $this->tableInfo($table);
        if (!$info->isEditable()) {
            return $this->readOnlyRedirect($info);
        }
        $history = $this->session->get(self::IMPORT_HISTORY_KEY, []);
        $historyId = $post->getString('history_id');
        $historyIndex = null;
        if (is_array($history)) {
            foreach ($history as $index => $entry) {
                if (is_array($entry) && ($entry['id'] ?? null) === $historyId && ($entry['table'] ?? null) === $info->name) {
                    $historyIndex = $index;
                    break;
                }
            }
        }
        if (!is_array($history) || $historyIndex === null) {
            $this->session->setFlash(self::FLASH_ERROR, 'The import history entry is unavailable.');
            return new RedirectResponse($this->gridUrl($info->name, []));
        }

        $entry = $history[$historyIndex];
        if (($entry['kind'] ?? '') !== 'rows'
            || ($entry['status'] ?? '') !== 'completed'
            || ($entry['undoable'] ?? false) !== true
            || !hash_equals((string) ($entry['connectionFingerprint'] ?? ''), hash('sha256', serialize($this->connections->profile() ?? [])))
            || !is_array($entry['tracked'] ?? null)) {
            $this->session->setFlash(self::FLASH_ERROR, 'This import cannot be undone on the current database connection.');
            return new RedirectResponse($this->gridUrl($info->name, []));
        }

        $profile = $this->connections->profile() ?? [];
        try {
            $undo = $this->connections->tabularDataImporter()->undo(
                $info->name,
                $entry['tracked'],
                ($profile['driver'] ?? '') !== 'sqlite',
            );
        } catch (StudioException | QueryException | TransactionException $exception) {
            $this->session->setFlash(self::FLASH_ERROR, $exception->getMessage());
            return new RedirectResponse($this->gridUrl($info->name, []));
        }

        $history[$historyIndex]['status'] = 'undone';
        $history[$historyIndex]['undoneRows'] = $undo['deleted'];
        $history[$historyIndex]['missingRows'] = $undo['missing'];
        $history[$historyIndex]['undoable'] = false;
        unset($history[$historyIndex]['tracked']);
        $this->session->set(self::IMPORT_HISTORY_KEY, array_slice(array_values($history), 0, self::IMPORT_HISTORY_LIMIT));
        $this->session->setFlash(self::FLASH_SUCCESS, sprintf(
            'Import undo completed: %d row(s) deleted; %d row(s) were already absent.',
            $undo['deleted'],
            $undo['missing'],
        ));

        return new RedirectResponse($this->gridUrl($info->name, []));
    }

    private function importRows(string $table, mixed $pending, ParameterBag $post): ResponseInterface
    {
        $this->gate->assertPermission('database.data.write');
        $info = $this->tableInfo($table);
        if (!$info->isEditable()) {
            return $this->readOnlyRedirect($info);
        }
        $previewId = $post->getString('preview_id');
        if (!is_array($pending)
            || ($pending['kind'] ?? '') !== 'rows'
            || !hash_equals((string) ($pending['id'] ?? ''), $previewId)
            || ($pending['table'] ?? null) !== $info->name
            || !is_int($pending['expires'] ?? null)
            || $pending['expires'] < time()
            || !hash_equals((string) ($pending['connection'] ?? ''), hash('sha256', serialize($this->connections->profile() ?? [])))
            || !is_array($pending['rows'] ?? null)) {
            $this->session->remove('studio.import.preview');
            $this->session->setFlash(self::FLASH_ERROR, 'The import preview expired. Upload the file again.');

            return new RedirectResponse($this->gridUrl($info->name, []));
        }

        try {
            $profile = $this->connections->profile() ?? [];
            $performance = new ImportPerformanceTracker();
            $import = $this->runObserved($performance, fn (): array => $this->connections->tabularDataImporter()->importTracked(
                $info->name,
                $pending['rows'],
                ($profile['driver'] ?? '') !== 'sqlite',
                $performance,
            ));
        } catch (StudioException | QueryException | TransactionException $e) {
            $performance->rejected(count($pending['rows']));
            $this->recordImportHistory([
                'kind' => 'rows',
                'format' => (string) ($pending['format'] ?? 'data'),
                'source' => (string) ($pending['source'] ?? 'Pasted data'),
                'table' => $info->name,
                'bytes' => (int) ($pending['bytes'] ?? 0),
                'records' => count($pending['rows']),
                'statements' => 0,
                'affectedRows' => 0,
                'status' => 'failed',
                'completedStatements' => 0,
                'report' => $performance->report()->toArray(),
            ]);
            $this->session->remove('studio.import.preview');
            $this->session->setFlash(self::FLASH_ERROR, $e->getMessage());

            return new RedirectResponse($this->gridUrl($info->name, []));
        }

        $this->session->remove('studio.import.preview');
        $this->recordImportHistory([
            'kind' => 'rows',
            'format' => (string) ($pending['format'] ?? 'data'),
            'source' => (string) ($pending['source'] ?? 'Pasted data'),
            'table' => $info->name,
            'bytes' => (int) ($pending['bytes'] ?? 0),
            'records' => $import['count'],
            'statements' => 0,
            'affectedRows' => $import['count'],
            'status' => 'completed',
            'tracked' => $import['tracked'],
            'report' => $performance->report()->toArray(),
        ]);
        $this->session->setFlash(
            self::FLASH_SUCCESS,
            sprintf('%d row(s) imported into "%s". Existing rows were kept.', $import['count'], $info->name)
        );

        return new RedirectResponse($this->gridUrl($info->name, []));
    }

    private function importSql(string $table, ParameterBag $post): ResponseInterface
    {
        $this->gate->assertPermission('database.query');
        return $this->executeSqlImport($table, $post->getString('preview_id'), $post->getString('confirm_risks'));
    }

    private function previewImport(string $table, RequestInterface $request, ParameterBag $post): ResponseInterface
    {
        if ($post->getString('stage') !== 'preview') {
            $this->session->setFlash(self::FLASH_ERROR, 'Choose Preview before importing a file.');
            return new RedirectResponse($this->gridUrl($table, []));
        }

        $format = strtolower($post->getString('format', 'auto'));
        try {
            [$fileName, $contents] = $this->importSource($request);
            $profile = $this->connections->profile() ?? [];
            $sqlImporter = new SqlScriptImporter();
            if ($format === 'auto' && $sqlImporter->looksLikeSql($contents)) {
                $format = 'sql';
            }
            if ($format === 'sql') {
                $this->gate->assertPermission('database.query');
                $info = $this->tableInfo($table);
                $statements = $sqlImporter->parse($contents, $profile['driver'] ?? '');
                $descriptions = $sqlImporter->describe($statements);
                $needsPermission = $sqlImporter->needsDestructivePermission($statements);
                $previewId = bin2hex(random_bytes(24));
                $this->session->set('studio.import.preview', [
                    'kind' => 'sql',
                    'id' => $previewId,
                    'table' => $info->name,
                    'source' => $fileName,
                    'bytes' => strlen($contents),
                    'statements' => $statements,
                    'requiresPermission' => $needsPermission,
                    'connection' => hash('sha256', serialize($profile)),
                    'expires' => time() + 600,
                ]);

                return $this->render('studio/sql-import-preview', [
                    'activePage' => 'data-browser',
                    'pageTitle' => 'SQL import preview · ' . $info->name,
                    'tableName' => $info->name,
                    'sqlSource' => $fileName,
                    'sqlByteCount' => strlen($contents),
                    'sqlStatementCount' => count($statements),
                    'sqlStatements' => $descriptions,
                    'sqlRequiresPermission' => $needsPermission,
                    'sqlPermissionGranted' => $this->destructiveSqlAllowed(),
                    'sqlPreviewId' => $previewId,
                    'importAction' => $this->router->route('studio.import', ['table' => $info->name]),
                    'cancelUrl' => $this->gridUrl($info->name, []),
                ]);
            }
            $this->gate->assertPermission('database.data.write');
            $info = $this->tableInfo($table);
            if (!$info->isEditable()) {
                return $this->readOnlyRedirect($info);
            }
            $preview = $this->connections->tabularDataImporter()->preview($info->name, $format, $contents);
        } catch (StudioException $e) {
            $this->session->setFlash(self::FLASH_ERROR, $e->getMessage());

            return new RedirectResponse($this->gridUrl($table, []));
        }

        $previewId = bin2hex(random_bytes(24));
        $this->session->set('studio.import.preview', [
            'id' => $previewId,
            'kind' => 'rows',
            'table' => $info->name,
            'format' => $preview['format'],
            'source' => $fileName,
            'bytes' => $preview['bytes'],
            'rows' => $preview['rows'],
            'connection' => hash('sha256', serialize($this->connections->profile() ?? [])),
            'expires' => time() + 600,
        ]);
        $previewRows = [];
        foreach (array_slice($preview['rows'], 0, TabularDataImporter::PREVIEW_ROWS) as $row) {
            $cells = [];
            foreach ($preview['columns'] as $column) {
                $value = $row[$column] ?? null;
                $display = $value === null ? 'NULL' : $value;
                $cells[] = ['value' => mb_strlen($display) > 160 ? mb_substr($display, 0, 157) . '…' : $display];
            }
            $previewRows[] = ['cells' => $cells];
        }

        return $this->render('studio/import-preview', [
            'pageTitle' => 'Import preview · ' . $info->name,
            'tableName' => $info->name,
            'importFormat' => $preview['format'],
            'importFormatLabel' => strtoupper($preview['format']),
            'importFileName' => $fileName,
            'importRowCount' => count($preview['rows']),
            'importByteCount' => $preview['bytes'],
            'importNotices' => $preview['notices'],
            'importColumns' => $preview['columns'],
            'importPreviewRows' => $previewRows,
            'importPreviewRowsShown' => count($previewRows),
            'importPreviewOmitted' => max(0, count($preview['rows']) - count($previewRows)),
            'importPreviewId' => $previewId,
            'importAction' => $this->router->route('studio.import', ['table' => $info->name]),
            'cancelUrl' => $this->gridUrl($info->name, []),
        ]);
    }

    private function executeSqlImport(string $table, string $previewId, string $riskConfirmation): ResponseInterface
    {
        $pending = $this->session->get('studio.import.preview');
        $profile = $this->connections->profile() ?? [];
        if (!is_array($pending)
            || ($pending['kind'] ?? '') !== 'sql'
            || !hash_equals((string) ($pending['id'] ?? ''), $previewId)
            || ($pending['table'] ?? null) !== $table
            || !is_int($pending['expires'] ?? null)
            || $pending['expires'] < time()
            || !hash_equals((string) ($pending['connection'] ?? ''), hash('sha256', serialize($profile)))
            || !is_array($pending['statements'] ?? null)) {
            $this->session->remove('studio.import.preview');
            $this->session->setFlash(self::FLASH_ERROR, 'The SQL preview expired or the active database changed. Prepare the script again.');

            return new RedirectResponse($this->gridUrl($table, []));
        }

        $importer = new SqlScriptImporter();
        $statements = array_values(array_filter($pending['statements'], 'is_string'));
        if ($statements === [] || count($statements) !== count($pending['statements']) || count($statements) > SqlScriptImporter::MAX_STATEMENTS) {
            $this->session->remove('studio.import.preview');
            $this->session->setFlash(self::FLASH_ERROR, 'The SQL preview is invalid. Prepare the script again.');
            return new RedirectResponse($this->gridUrl($table, []));
        }
        $needsPermission = $importer->needsDestructivePermission($statements);
        if ($needsPermission && !$this->destructiveSqlAllowed()) {
            $this->session->setFlash(self::FLASH_ERROR, 'This script can modify existing data or database structures. Set STUDIO_ALLOW_DESTRUCTIVE_SQL=true in the development environment to permit it.');
            return new RedirectResponse($this->gridUrl($table, []));
        }
        if ($needsPermission && $riskConfirmation !== 'yes') {
            $this->session->setFlash(self::FLASH_ERROR, 'Confirm that you understand the SQL script may modify or remove data or database structures.');
            return new RedirectResponse($this->gridUrl($table, []));
        }

        $completedStatements = 0;
        $performance = new ImportPerformanceTracker();
        try {
            $result = $this->runObserved($performance, fn (): array => $importer->execute($this->connections->database(), $statements, $completedStatements, $performance));
        } catch (\Throwable $exception) {
            $this->session->remove('studio.import.preview');
            $this->recordImportHistory([
                'kind' => 'sql',
                'format' => 'sql',
                'source' => (string) ($pending['source'] ?? 'SQL script'),
                'table' => $table,
                'bytes' => (int) ($pending['bytes'] ?? 0),
                'records' => 0,
                'statements' => count($statements),
                'affectedRows' => 0,
                'completedStatements' => $completedStatements,
                'status' => 'failed',
                'report' => $performance->report()->toArray(),
            ]);
            $this->session->setFlash(self::FLASH_ERROR, sprintf(
                'SQL script failed after %d of %d statement(s): %s',
                $completedStatements,
                count($statements),
                $exception->getMessage(),
            ));

            return new RedirectResponse($this->gridUrl($table, []));
        }

        $this->session->remove('studio.import.preview');
        $this->recordImportHistory([
            'kind' => 'sql',
            'format' => 'sql',
            'source' => (string) ($pending['source'] ?? 'SQL script'),
            'table' => $table,
            'bytes' => (int) ($pending['bytes'] ?? 0),
            'records' => $result['returnedRows'],
            'statements' => $result['statements'],
            'affectedRows' => $result['affectedRows'],
            'completedStatements' => $result['statements'],
            'status' => 'completed',
            'report' => $performance->report()->toArray(),
        ]);
        $this->session->setFlash(self::FLASH_SUCCESS, sprintf(
            'SQL script completed: %d statement(s), %d row(s) affected.',
            $result['statements'],
            $result['affectedRows'],
        ));

        return new RedirectResponse($this->gridUrl($table, []));
    }

    /**
     * Runs one import with the transaction observer installed, so the report
     * carries the real commit/rollback measurements taken by the database
     * layer. The scope is exclusive for its duration and the observer is
     * restored even when the import fails. When the active database does not
     * implement TransactionObserverAwareInterface, the import runs unobserved
     * and the report keeps its "Not measured" entries.
     */
    private function runObserved(ImportPerformanceTracker $performance, callable $work): mixed
    {
        $database = $this->connections->database();
        if (!$database instanceof TransactionObserverAwareInterface) {
            return $work();
        }

        return $database->withTransactionObserver(new ImportTransactionObserver($performance), $work);
    }

    private static function formatMeasuredDuration(?float $ms): string
    {
        return $ms !== null
            ? sprintf('%.1f ms (attempts, success and failure)', $ms)
            : 'Not measured (no transaction observation available)';
    }

    /**
     * The performance report of the most recent import of this table that has
     * one, shaped for direct rendering by the browse view: every label and
     * badge class is resolved here so the template stays presentation-free.
     * Returns null when no recorded import carries a report (legacy entries,
     * or no imports).
     *
     * @return array<string, mixed>|null
     */
    public function latestImportReport(string $table): ?array
    {
        foreach ($this->importHistory($table) as $entry) {
            $stored = $entry['report'] ?? null;
            if (!is_array($stored)) {
                continue;
            }
            $report = ImportPerformanceReport::fromArray($stored);
            if ($report === null) {
                continue;
            }

            $stateLabel = match ($report->transactionState) {
                'committed' => 'Committed',
                'rolled-back' => 'Rolled back',
                default => 'Not applicable (failed before the transaction started)',
            };
            $stateLevel = match ($report->transactionState) {
                'committed' => 'ok',
                'rolled-back' => 'failed',
                default => '',
            };

            $summary = [
                ['value' => $report->durationLabel(), 'label' => 'Total duration'],
                ['value' => $report->peakMemoryLabel(), 'label' => 'Peak memory (process)'],
                ['value' => $report->startMemoryLabel(), 'label' => 'Memory at start'],
                ['value' => $report->throughputLabel() ?? 'Not measured', 'label' => 'Average throughput'],
            ];
            if ($report->rowsRead !== null) {
                $summary[] = ['value' => number_format($report->rowsRead), 'label' => 'Rows read'];
                $summary[] = ['value' => number_format($report->rowsImported ?? 0), 'label' => 'Rows imported'];
                $summary[] = ['value' => number_format($report->rowsIgnored ?? 0), 'label' => 'Rows ignored'];
                $summary[] = ['value' => number_format($report->rowsRejected ?? 0), 'label' => 'Rows rejected'];
            } elseif ($report->statements !== null) {
                $summary[] = ['value' => number_format($report->statements), 'label' => 'Statements executed'];
                $summary[] = ['value' => number_format($report->affectedRows ?? 0), 'label' => 'Rows affected'];
                $summary[] = ['value' => number_format($report->returnedRows ?? 0), 'label' => 'Rows returned'];
            }

            $transaction = [
                ['label' => 'Transactional mode', 'value' => $report->transactionMode, 'level' => ''],
                ['label' => 'Final state', 'value' => $stateLabel, 'level' => $stateLevel],
                ['label' => 'Transactions used', 'value' => $report->transactionCount === null ? 'Not available' : number_format($report->transactionCount), 'level' => ''],
                ['label' => 'Commit duration (physical)', 'value' => self::formatMeasuredDuration($report->commitDurationMs), 'level' => ''],
                ['label' => 'Rollback duration (physical)', 'value' => self::formatMeasuredDuration($report->rollbackDurationMs), 'level' => ''],
            ];
            if ($report->logicalCommitDurationMs !== null) {
                $transaction[] = ['label' => 'Savepoint release duration (logical)', 'value' => sprintf('%.1f ms (attempts, success and failure)', $report->logicalCommitDurationMs), 'level' => ''];
            }
            if ($report->logicalRollbackDurationMs !== null) {
                $transaction[] = ['label' => 'Savepoint rollback duration (logical)', 'value' => sprintf('%.1f ms (attempts, success and failure)', $report->logicalRollbackDurationMs), 'level' => ''];
            }
            if ($report->physicalCommitCount !== null) {
                $transaction[] = ['label' => 'Physical commits', 'value' => number_format($report->physicalCommitCount), 'level' => ''];
            }
            if ($report->physicalRollbackCount !== null) {
                $transaction[] = ['label' => 'Physical rollbacks', 'value' => number_format($report->physicalRollbackCount), 'level' => ''];
            }
            if ($report->logicalCommitCount !== null) {
                $transaction[] = ['label' => 'Savepoint releases', 'value' => number_format($report->logicalCommitCount), 'level' => ''];
            }
            if ($report->logicalRollbackCount !== null) {
                $transaction[] = ['label' => 'Savepoint rollbacks', 'value' => number_format($report->logicalRollbackCount), 'level' => ''];
            }
            if ($report->failedCommitCount !== null) {
                $transaction[] = ['label' => 'Failed commit attempts', 'value' => number_format($report->failedCommitCount), 'level' => $report->failedCommitCount > 0 ? 'failed' : ''];
            }
            if ($report->failedRollbackCount !== null) {
                $transaction[] = ['label' => 'Failed rollback attempts', 'value' => number_format($report->failedRollbackCount), 'level' => $report->failedRollbackCount > 0 ? 'failed' : ''];
            }

            $steps = array_map(
                static fn (string $name, float $ms): array => ['name' => $name, 'ms' => sprintf('%.1f ms', $ms)],
                array_keys($report->steps),
                array_values($report->steps),
            );

            $diagnostics = [
                'source' => (string) ($entry['source'] ?? ''),
                'status' => (string) ($entry['status'] ?? ''),
                'format' => strtoupper((string) ($entry['format'] ?? '')),
                'at' => (string) ($entry['at'] ?? ''),
                'summary' => $summary,
                'transaction' => $transaction,
                'steps' => $steps,
                'recovery' => $report->recovery,
                'completedAt' => $report->completedAt,
            ];

            return $diagnostics;
        }

        return null;
    }

    /** @param array<string, mixed> $entry */
    private function recordImportHistory(array $entry): void
    {
        $history = $this->importHistory();
        $profile = $this->connections->displayProfile() ?? [];
        $entry['id'] = bin2hex(random_bytes(16));
        $entry['connectionFingerprint'] = hash('sha256', serialize($this->connections->profile() ?? []));
        $entry['undoable'] = ($entry['kind'] ?? '') === 'rows'
            && ($entry['status'] ?? '') === 'completed'
            && is_array($entry['tracked'] ?? null)
            && $entry['tracked'] !== [];
        $entry['database'] = (string) ($profile['database'] ?? '');
        $entry['at'] = gmdate('Y-m-d H:i:s');
        array_unshift($history, $entry);
        $this->session->set(self::IMPORT_HISTORY_KEY, array_slice($history, 0, self::IMPORT_HISTORY_LIMIT));
    }

    /** @return list<array<string, mixed>> */
    public function importHistory(?string $table = null): array
    {
        $history = $this->session->get(self::IMPORT_HISTORY_KEY, []);
        if (!is_array($history)) {
            return [];
        }

        $entries = array_values(array_filter(array_slice($history, 0, self::IMPORT_HISTORY_LIMIT), 'is_array'));
        // Session data can outlive a deploy, so older history entries may not
        // contain fields introduced by newer Studio versions.
        foreach ($entries as &$entry) {
            $entry += [
                'id' => '',
                'table' => '',
                'at' => '',
                'database' => '',
                'source' => '',
                'format' => '',
                'records' => 0,
                'affectedRows' => 0,
                'statements' => 0,
                'status' => 'failed',
                'kind' => 'rows',
                'completedStatements' => 0,
                'undoneRows' => 0,
                'undoable' => false,
                'report' => null,
            ];
            // Never make legacy entries undoable simply because they lack the
            // tracking metadata added with safe undo support.
            $entry['undoable'] = ($entry['undoable'] ?? false) === true
                && is_array($entry['tracked'] ?? null)
                && $entry['tracked'] !== []
                && is_string($entry['connectionFingerprint'] ?? null)
                && $entry['connectionFingerprint'] !== '';
        }
        unset($entry);
        if ($table !== null) {
            $entries = array_values(array_filter($entries, static fn (array $entry): bool => ($entry['table'] ?? null) === $table));
        }
        return $entries;
    }

    private function destructiveSqlAllowed(): bool
    {
        return in_array(strtolower(trim(Env::raw('STUDIO_ALLOW_DESTRUCTIVE_SQL') ?? '')), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * @return array{string, string}
     */
    private function importSource(RequestInterface $request): array
    {
        $pasted = $request->getPostParams()->getString('import_content');
        if (trim($pasted) !== '') {
            if (strlen($pasted) > TabularDataImporter::MAX_FILE_BYTES) {
                throw InvalidBrowseRequestException::create(sprintf('Pasted data is limited to %d KiB.', intdiv(TabularDataImporter::MAX_FILE_BYTES, 1024)));
            }
            return ['Pasted data', $pasted];
        }
        $file = $request->getFiles()->get('import_file');
        if (!$file instanceof FileInterface) {
            throw InvalidBrowseRequestException::create('Drop a file or paste data to prepare an import.');
        }
        if ($file->getError() !== UPLOAD_ERR_OK) {
            $message = match ($file->getError()) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The uploaded file exceeds the server upload limit.',
                UPLOAD_ERR_PARTIAL => 'The uploaded file was incomplete. Try again.',
                UPLOAD_ERR_NO_FILE => 'Choose a CSV, TSV, JSON, JSON Lines, or SQL file to import.',
                UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION => 'The server could not receive the uploaded file.',
                default => 'The uploaded file has an invalid upload status.',
            };
            throw InvalidBrowseRequestException::create($message);
        }

        $path = $file->getTmpName();
        if (!is_uploaded_file($path)) {
            throw InvalidBrowseRequestException::create('The uploaded file is no longer available. Choose it again.');
        }
        $size = filesize($path);
        if ($size === false || $size < 1) {
            throw InvalidBrowseRequestException::create('The uploaded file is empty or could not be read.');
        }
        if ($size > TabularDataImporter::MAX_FILE_BYTES) {
            throw InvalidBrowseRequestException::create(sprintf(
                'Import files are limited to %d KiB.',
                intdiv(TabularDataImporter::MAX_FILE_BYTES, 1024)
            ));
        }
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw InvalidBrowseRequestException::create('The uploaded file could not be read.');
        }

        return [$file->getName(), $contents];
    }

}

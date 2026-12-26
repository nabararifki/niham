<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use App\Exceptions\ImportFailure;
use App\Models\User;
use App\Traits\CoercesImportValues;
use App\Traits\SanitizesImportDates;

class ProcessImportJob implements ShouldQueue
{
    use CoercesImportValues, Dispatchable, InteractsWithQueue, Queueable, SanitizesImportDates, SerializesModels;

    /**
     * Number of seconds the job can run before timing out.
     */
    public int $timeout = 600;

    /**
     * Number of times the job may be attempted.
     */
    public int $tries = 1;

    /**
     * Progress update interval (rows).
     */
    private const BATCH_SIZE = 500;

    /**
     * Cache TTL for progress tracking (seconds).
     */
    private const CACHE_TTL = 600;

    /**
     * @param int        $userId         Authenticated user ID
     * @param string     $tempFilePath   Relative path within 'local' disk (e.g. "temp/import_xxx.xlsx")
     * @param array      $mappingPayload The full mapping payload from the frontend
     * @param int|string $selectedSheet  Sheet index or name
     * @param string     $attemptId      Identifies this dispatch; see isCurrentAttempt()
     */
    public function __construct(
        public int $userId,
        public string $tempFilePath,
        public array $mappingPayload,
        public int|string $selectedSheet,
        public string $attemptId,
    ) {}

    /**
     * Cache key for this user's import progress.
     */
    private function progressKey(): string
    {
        return 'import_progress_' . $this->userId;
    }

    /**
     * Whether this job is still the import the user is actually waiting on.
     *
     * The progress record is shared per user, so it doubles as the authority on
     * which attempt is current: processMapping() stamps every dispatch with a
     * fresh import_id, and cancel() flips the status. A job whose id no longer
     * matches has been superseded by a newer upload.
     *
     * Superseded and cancelled jobs must touch nothing shared — not the progress
     * record, not the staging table, and not the temp file, which the newer
     * attempt may be reading from at this very moment.
     */
    private function isCurrentAttempt(): bool
    {
        $progress = Cache::get($this->progressKey());

        if (! is_array($progress)) {
            return false;
        }

        if (($progress['import_id'] ?? null) !== $this->attemptId) {
            return false;
        }

        return ($progress['status'] ?? '') !== 'cancelled';
    }

    /**
     * Update progress in cache. No-op once this attempt is no longer current.
     *
     * $errorCode is a translation key, never prose: this runs in a queue worker
     * with no session, so it cannot know the importer's locale. status() resolves
     * it. The raw exception text stays in the log, where it is useful and where
     * leaking absolute server paths is harmless.
     */
    private function setProgress(
        string $status,
        int $processed,
        int $total,
        ?string $errorCode = null,
        ?string $errorDetail = null,
        int $skipped = 0
    ): void {
        if (! $this->isCurrentAttempt()) {
            return;
        }

        $percentage = $total > 0 ? min(100, (int) round(($processed / $total) * 100)) : 0;

        Cache::put($this->progressKey(), [
            'status'       => $status,
            'percentage'   => $percentage,
            'processed'    => $processed,
            'total'        => $total,
            // Rows the file contained but the import did not stage, because every
            // mapped column was empty for them. review() turns this into the banner
            // that tells the user it happened — the alternative is a row count that
            // quietly disagrees with the file they uploaded.
            'skipped'      => $skipped,
            'error'        => '',
            'error_code'   => $errorCode,
            // Diagnostic, not user-facing copy. status() only releases it to a
            // super-admin; see the note there.
            'error_detail' => $errorDetail,
            'import_id'    => $this->attemptId,
        ], self::CACHE_TTL);
    }

    /**
     * A one-line technical description of a failure, safe to show a super-admin.
     *
     * The class name and message, nothing else. No stack trace, and every absolute
     * path reduced to its basename — the earlier fix removed raw exception text
     * from the UI precisely because it leaked the server's filesystem layout, and
     * putting a "Show Details" button in front of the same string would undo that.
     */
    protected function describeFailure(\Throwable $e): string
    {
        $message = $e->getMessage();

        // getMessage() usually holds no trace, but a wrapped exception can carry one
        // inline. Cut at the first frame marker so a re-thrown error cannot smuggle
        // a trace through a field that promises not to contain one.
        $message = preg_split('/(Stack trace:|#\d+\s)/', $message)[0] ?? $message;

        // Strip the application root first, then any remaining absolute path.
        $message = str_replace(base_path(), '', $message);
        $message = preg_replace('#(/[^\s:()"\']+)+/([^\s:()"\']+)#', '$2', $message) ?? $message;

        $message = trim(preg_replace('/\s+/', ' ', $message) ?? '');
        $message = mb_substr($message, 0, 300);

        return class_basename($e) . ($message !== '' ? ': ' . $message : '');
    }

    /**
     * Reduce a thrown error to one of the codes the UI knows how to explain.
     *
     * Only distinctions that are cheap *and* actionable earn their own code —
     * telling someone their file is not a readable spreadsheet suggests a
     * different fix than telling them no header row could be found.
     */
    private function classifyFailure(\Throwable $e): string
    {
        if ($e instanceof ImportFailure) {
            return $e->code_;
        }

        // OpenSpout throws these for anything from a truncated upload to a .csv
        // renamed .xlsx. Both reader families share the same base exception.
        if ($e instanceof \OpenSpout\Common\Exception\IOException
            || $e instanceof \OpenSpout\Reader\Exception\ReaderException
            || $e instanceof \OpenSpout\Common\Exception\UnsupportedTypeException) {
            return ImportFailure::UNREADABLE;
        }

        return ImportFailure::GENERIC;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        // Raise memory limit for large XLSX shared-string tables
        @ini_set('memory_limit', '512M');

        try {
            $this->processFile();
        } catch (\Throwable $e) {
            Log::error('ProcessImportJob failed: ' . $e->getMessage(), [
                'user_id' => $this->userId,
                'file'    => $this->tempFilePath,
                'trace'   => $e->getTraceAsString(),
            ]);

            $this->setProgress('failed', 0, 0, $this->classifyFailure($e), $this->describeFailure($e));
        } finally {
            // Only the current attempt is allowed to clean up.
            //
            // A cancelled attempt deliberately keeps its temp file so the user can
            // retry from the mapping page. A superseded attempt must keep it too,
            // for a sharper reason: the newer import may be streaming that very
            // same file (cancel → reload → re-submit the same mapping page reuses
            // temp_file_path), and deleting it would break the live import.
            // Whatever is left behind is swept hourly by app:clean-abandoned-imports.
            if ($this->isCurrentAttempt()) {
                // Settle the terminal status BEFORE deciding about the file. A job
                // that fell out of processFile() without a verdict is a failure, and
                // failures keep their file — reversing this order would delete it and
                // only then admit the import failed.
                $currentProgress = Cache::get($this->progressKey());
                if (is_array($currentProgress) && !in_array($currentProgress['status'] ?? '', ['completed', 'failed'], true)) {
                    Log::warning('ProcessImportJob ended without terminal status. Forcing failed.', [
                        'user_id' => $this->userId,
                        'current' => $currentProgress,
                    ]);
                    $this->setProgress(
                        'failed',
                        $currentProgress['processed'] ?? 0,
                        $currentProgress['total'] ?? 0,
                        ImportFailure::INTERRUPTED,
                    );
                }

                // A failed parse keeps its file for the same reason a cancelled one
                // does: it is the user's only way back. Deleting it here is what used
                // to force a full re-upload — the file the user picked was already
                // gone by the time they finished reading the error.
                $finalStatus = Cache::get($this->progressKey())['status'] ?? '';

                if ($finalStatus !== 'failed') {
                    try {
                        if (Storage::disk('local')->exists($this->tempFilePath)) {
                            Storage::disk('local')->delete($this->tempFilePath);
                        }
                    } catch (\Throwable $cleanupErr) {
                        Log::warning('Failed to cleanup temp file: ' . $cleanupErr->getMessage());
                    }
                }
            }
        }
    }

    /**
     * Core streaming logic: reads via OpenSpout, maps columns, streams to DB.
     */
    private function processFile(): void
    {
        // Stop before the destructive DELETE below. A job that was cancelled, or
        // superseded by a newer upload, would otherwise wipe the staging rows of
        // the import the user is actually waiting on — the delete runs first and
        // used to be reached with no cancellation check in front of it at all.
        if (! $this->isCurrentAttempt()) {
            Log::info('ProcessImportJob skipped: attempt cancelled or superseded.', [
                'user_id'    => $this->userId,
                'attempt_id' => $this->attemptId,
                'file'       => $this->tempFilePath,
            ]);
            return;
        }

        if (!Storage::disk('local')->exists($this->tempFilePath)) {
            throw ImportFailure::fileMissing('Temporary import file not found: ' . $this->tempFilePath);
        }
        $fullPath  = Storage::disk('local')->path($this->tempFilePath);
        $extension = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));

        $user        = User::with('department')->findOrFail($this->userId);
        $isExecutive = $user->hasExecutiveOversight();

        // ── Resolve property_id for tenant isolation in the staging table ─
        $importState = Cache::get('import_state_' . $this->userId) ?? [];
        $propertyId  = $user->isSuperAdmin()
            ? ($importState['property_id'] ?? $user->activePropertyId())
            : $user->property_id;

        if (!$propertyId) {
            throw ImportFailure::noProperty('Cannot resolve property_id for user ' . $this->userId . '. Import aborted.');
        }

        $expectedHeader = $importState['true_header'] ?? [];
        $mapping        = $this->mappingPayload['mapping'] ?? [];

        // originalColumnIndex => displayName, resolved once by AssetImportService::peek().
        //
        // Read rather than re-derived: peek() may name a column from a merge range or
        // synthesise one for a headerless column, and neither name exists in any cell,
        // so searching the raw header row for it would miss or — worse — land on the
        // merge's first column for every column in the range. Empty for import_state
        // written before this shipped, which falls back to the raw-header search below.
        $headerColumns = $importState['header_columns'] ?? [];

        // Set only when the user overrode header auto-detection on the mapping page.
        // It travels through import_state rather than the constructor deliberately:
        // adding a constructor argument would break every job already serialised in
        // the `jobs` table and force a queue drain on deploy, as v0.14.5 did.
        $headerRowIndex = $importState['header_row_index'] ?? null;
        $headerRowIndex = is_numeric($headerRowIndex) ? (int) $headerRowIndex : null;

        $options = $extension === 'csv' ? new \OpenSpout\Reader\CSV\Options() : new \OpenSpout\Reader\XLSX\Options();
        $reader  = $extension === 'csv' ? new \OpenSpout\Reader\CSV\Reader($options) : new \OpenSpout\Reader\XLSX\Reader($options);

        $reader->open($fullPath);

        $header        = null;
        $processedRows = 0;
        $skippedRows   = 0;
        $sheetIndex    = 0;
        $targetSheet   = is_numeric($this->selectedSheet) ? (int) $this->selectedSheet : 0;
        $resultsChunk  = [];
        $now           = now()->toDateTimeString();

        // Clear any existing staging rows for this user+property session
        DB::table('temporary_asset_imports')
            ->where('user_id', $this->userId)
            ->where('property_id', $propertyId)
            ->delete();

        // Pre-count data rows with a second pass over the same file so the progress
        // bar can show a meaningful percentage. It is handed the mapping because it
        // must select rows by exactly the rule the loop below uses; see the note on
        // the method.
        $totalRows = $this->countDataRows(
            $fullPath,
            $extension,
            $targetSheet,
            $expectedHeader,
            $headerRowIndex,
            $mapping,
            $headerColumns,
        );

        $this->setProgress('processing', 0, $totalRows);

        foreach ($reader->getSheetIterator() as $sheet) {
            if ($sheetIndex !== $targetSheet) {
                $sheetIndex++;
                continue;
            }

            $rowNumber = 0;

            foreach ($sheet->getRowIterator() as $row) {
                // Every cell shape goes through the shared reader, including the
                // ones a bare (string) cast cannot survive — a duration cell used to
                // throw here and take the whole import down with it — and the
                // formula cells whose computed value sits behind a second accessor.
                $cells = $this->rowToStrings($row);

                $currentRow = $rowNumber++;

                if ($header === null) {
                    // An explicit choice wins outright. Content matching cannot be
                    // used as a fallback here: on a file with a repeated or
                    // near-duplicate row it would latch onto an earlier row than the
                    // one the user picked and silently shift the whole data offset.
                    if ($headerRowIndex !== null) {
                        if ($currentRow === $headerRowIndex) {
                            $header = $cells;
                        }
                        continue;
                    }

                    if (!empty($expectedHeader) && count(array_intersect($cells, $expectedHeader)) >= 2) {
                        $header = $cells;
                        continue;
                    }
                    if (empty($expectedHeader) && count(array_filter($cells)) >= 2) {
                        $header = $cells;
                        continue;
                    }
                    continue;
                }

                // A row carrying nothing in any column the user actually mapped is
                // not data — it is a blank or leftover row, and staging it only
                // gives the user something to delete by hand. A value in an IGNORED
                // column does not count: the user said that column is not part of
                // the import, so it cannot be the sole reason a row survives.
                //
                // This used to be a hardcoded test on four fields (tag, name,
                // category, serial_number), which dropped a row whose only mapped
                // value was, say, Remarks — data the user had deliberately mapped,
                // discarded without a word.
                if (! $this->rowHasMappedValue($mapping, $header, $headerColumns, $cells)) {
                    $skippedRows++;
                    continue;
                }

                $getCombined = fn (string $fieldId): string
                    => $this->combinedValue($fieldId, $mapping, $header, $headerColumns, $cells);

                $statusRaw = strtolower($getCombined('status'));
                if (preg_match('/(aktif|active|in.?service|baik|good|bagus)/i', $statusRaw)) {
                    $status = 'in_service';
                } elseif (preg_match('/(rusak|broken|out.?of.?service|tidak.?aktif|inactive|non.?aktif)/i', $statusRaw)) {
                    $status = 'out_of_service';
                } elseif (preg_match('/(disposed|dibuang|dihapus|removed|scrap)/i', $statusRaw)) {
                    $status = 'disposed';
                } else {
                    $status = 'in_service';
                }

                $tag  = $getCombined('tag');
                $name = $getCombined('name');

                $isEmpty   = empty($name) && empty($tag);
                $isInvalid = $isEmpty ? false : (empty($name));

                // Typed columns keep the raw text when it will not convert, and
                // record why. The row still imports: is_invalid stays exactly what
                // it has always meant (no name, no category), and storeBatch()
                // already drops an unusable date or cost at save. What is new is
                // that the drop is no longer silent — the review page can say which
                // cell it was and what it contained.
                $rawServiceType = trim($getCombined('service_type'));
                $rawDate        = $getCombined('purchase_date');
                $rawEolDate     = $getCombined('eol_date');
                $rawCost        = $getCombined('purchase_cost');
                $dateCast       = $this->coerceToDate($rawDate);
                $eolCast        = $this->coerceToDate($rawEolDate);
                $costCast       = $this->coerceToDecimal($rawCost);

                $notes = [];
                if ($dateCast['error'] !== null) {
                    $notes['purchase_date'] = $dateCast['error'];
                }
                if ($eolCast['error'] !== null) {
                    $notes['eol_date'] = $eolCast['error'];
                }
                if ($costCast['error'] !== null) {
                    $notes['purchase_cost'] = $costCast['error'];
                }

                $resultsChunk[] = [
                    'user_id'          => $this->userId,
                    'property_id'      => $propertyId,
                    'tag'              => $tag,
                    'name'             => $name,
                    'category_id'      => null,
                    'department_id'    => !$isExecutive ? $user->department_id : null,
                    'location'         => $getCombined('location'),
                    'service_type'     => $rawServiceType,
                    'status'           => $status,
                    'model'            => $getCombined('model'),
                    'serial_number'    => $getCombined('serial_number'),
                    // On failure the raw text is kept, not blanked — the user cannot
                    // correct a value they can no longer see.
                    'purchase_date'    => $dateCast['value'] ?? $rawDate,
                    'eol_date'         => $eolCast['value'] ?? $rawEolDate,
                    'purchase_cost'    => $costCast['value'] ?? ($rawCost ?: null),
                    'remarks'          => $getCombined('remarks'),
                    '_category_hint'   => $getCombined('category'),
                    '_department_hint' => !$isExecutive ? '' : $getCombined('department'),
                    '_coercion_notes'  => empty($notes) ? null : json_encode($notes),
                    'is_invalid'       => $isInvalid,
                    'created_at'       => $now,
                    'updated_at'       => $now,
                ];

                $processedRows++;

                if (count($resultsChunk) >= self::BATCH_SIZE) {
                    DB::table('temporary_asset_imports')->insert($resultsChunk);
                    $resultsChunk = [];

                    // Cancelled, or superseded by a newer upload → stop here.
                    if (! $this->isCurrentAttempt()) {
                        $reader->close();
                        return;
                    }
                    $this->setProgress('processing', $processedRows, $totalRows);
                }
            }
            break;
        }

        $reader->close();

        // No header was ever recognised, so nothing after it could be read as data.
        // This used to "succeed" with zero rows and drop the user on an empty review
        // page with no explanation — a silent failure is still a failure.
        if ($header === null) {
            throw ImportFailure::noHeader(
                'No header row matched the expected header in ' . $this->tempFilePath
            );
        }

        // Re-check before the final flush. For any file smaller than one chunk the
        // loop above never reaches a boundary, so this is the only cancellation
        // checkpoint such an import gets — previously it had none, and cancelling
        // a sub-500-row import silently imported it anyway.
        if (! $this->isCurrentAttempt()) {
            return;
        }

        if (!empty($resultsChunk)) {
            DB::table('temporary_asset_imports')->insert($resultsChunk);
        }

        $this->setProgress('completed', $processedRows, $processedRows, skipped: $skippedRows);

        Log::info('ProcessImportJob completed.', [
            'user_id'     => $this->userId,
            'rows'        => $processedRows,
            'skipped'     => $skippedRows,
            'property_id' => $propertyId,
        ]);
    }

    /**
     * The combined value of one target field for one row.
     *
     * Lifted out of processFile()'s loop so countDataRows() can reach it. The two
     * passes have to agree on which rows count as data, and the only way to
     * guarantee that is for both to ask the same method rather than each carrying
     * its own idea of "non-empty".
     */
    private function combinedValue(
        string $fieldId,
        array $mapping,
        array $header,
        array $headerColumns,
        array $cells
    ): string {
        $mapInfo = $mapping[$fieldId] ?? null;
        if (!$mapInfo || empty($mapInfo['columns'])) return '';

        $vals = [];
        foreach ($mapInfo['columns'] as $colName) {
            // header_columns is keyed by the column's real position, so a hit
            // returns the index to read directly. Falling back to the raw header
            // keeps pre-existing import sessions working.
            $colIdx = !empty($headerColumns)
                ? array_search($colName, $headerColumns, true)
                : array_search($colName, $header);

            if ($colIdx !== false && isset($cells[$colIdx]) && $cells[$colIdx] !== '') {
                $vals[] = $cells[$colIdx];
            }
        }

        return implode($mapInfo['separator'] ?? ' ', $vals);
    }

    /**
     * Whether a row carries anything in any column mapped to a target field.
     *
     * 'ignored' is a zone in the mapping payload like any other, holding the
     * columns the user dropped there — it must be excluded or a note parked in an
     * ignored column would keep an otherwise blank row alive. AssetImportController
     * excludes it the same way when it checks that at least one field is mapped.
     *
     * Emptiness is '' after coerceToString(), which trims strings and turns null
     * into '' — the pipeline's one definition, not a second one written here.
     *
     * Decided on raw mapped values, deliberately before any per-user adjustment:
     * processFile() blanks the department hint for non-executives, and countDataRows()
     * has no user at all, so testing the post-adjustment value would put the two
     * passes back out of step.
     */
    private function rowHasMappedValue(
        array $mapping,
        array $header,
        array $headerColumns,
        array $cells
    ): bool {
        foreach (array_keys($mapping) as $fieldId) {
            if ($fieldId === 'ignored') {
                continue;
            }

            if ($this->combinedValue($fieldId, $mapping, $header, $headerColumns, $cells) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Count the rows the import will actually stage, for the progress bar.
     *
     * A second pass over the same file: it opens its own reader, finds the header
     * the same way processFile() does, and counts the rows after it.
     *
     * It applies the mapping, which a pre-count would rather not have to do. It has
     * no choice: the import stages a row only when some mapped column holds a value,
     * so a count that used any looser rule — "any non-empty cell", as this did —
     * would size the bar against rows that never arrive, and the run would end
     * short of 100% by however many blank rows the file happened to have. Both
     * passes call rowHasMappedValue(); neither owns a copy of the rule.
     *
     * Protected, not private, so that agreement can be asserted directly rather
     * than inferred from a progress record the completed run overwrites.
     */
    protected function countDataRows(
        string $fullPath,
        string $extension,
        int $targetSheet,
        array $expectedHeader,
        ?int $headerRowIndex = null,
        array $mapping = [],
        array $headerColumns = [],
    ): int {
        $options = $extension === 'csv'
            ? new \OpenSpout\Reader\CSV\Options()
            : new \OpenSpout\Reader\XLSX\Options();
        $reader = $extension === 'csv'
            ? new \OpenSpout\Reader\CSV\Reader($options)
            : new \OpenSpout\Reader\XLSX\Reader($options);

        $reader->open($fullPath);

        $count      = 0;
        $header     = null;
        $sheetIndex = 0;

        foreach ($reader->getSheetIterator() as $sheet) {
            if ($sheetIndex !== $targetSheet) {
                $sheetIndex++;
                continue;
            }

            $rowNumber = 0;

            foreach ($sheet->getRowIterator() as $row) {
                // This pass runs BEFORE the import loop, so its cast is the first
                // thing any cell meets. It used to be a bare (string), with none of
                // processFile()'s guards, which meant one date-formatted cell
                // anywhere in the sheet threw "Object of class DateTimeImmutable
                // could not be converted to string" and ended the job with zero rows
                // written. Shared with the import loop for the same reason the row
                // rule below is.
                $cells = $this->rowToStrings($row);

                $currentRow = $rowNumber++;

                if ($header === null) {
                    // Must mirror processFile()'s rule exactly, or the progress bar
                    // counts against a different data offset than the one imported.
                    if ($headerRowIndex !== null) {
                        if ($currentRow === $headerRowIndex) {
                            $header = $cells;
                        }
                        continue;
                    }

                    $nonEmpty = count(array_filter($cells));
                    $overlap  = !empty($expectedHeader)
                        ? count(array_intersect($cells, $expectedHeader))
                        : $nonEmpty;

                    if ($overlap >= 2 || ($nonEmpty >= 2 && empty($expectedHeader))) {
                        $header = $cells;
                    }
                    continue;
                }

                // The header row is kept above, rather than just flagged, because
                // this is what needs it: without header_columns (an import session
                // started before that shipped) combinedValue() resolves a mapped
                // column name against the raw header row.
                if ($this->rowHasMappedValue($mapping, $header, $headerColumns, $cells)) {
                    $count++;
                }
            }
            break;
        }

        $reader->close();
        return $count;
    }

}

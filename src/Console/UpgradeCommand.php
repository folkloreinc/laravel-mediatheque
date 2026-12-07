<?php

namespace Folklore\Mediatheque\Console;

use Folklore\Mediatheque\Compat\ConfigConversion;
use Folklore\Mediatheque\Compat\LegacyConfig;
use Folklore\Mediatheque\Support\Docs;
use Folklore\Mediatheque\Support\LocalFiles;
use Folklore\Mediatheque\Support\MediathequeConfig;
use Folklore\Mediatheque\Support\OwnerlessUsages;
use Folklore\Mediatheque\Upgrade\Converter;
use Folklore\Mediatheque\Upgrade\Inspector;
use Folklore\Mediatheque\Upgrade\JsonDataColumns;
use Folklore\Mediatheque\Upgrade\LegacyConfigFile;
use Folklore\Mediatheque\Upgrade\LegacyTables;
use Folklore\Mediatheque\Upgrade\ReferenceRewriter;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Filesystem\Filesystem;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Converts a 1.x database to 2.0 (docs/decisions/0002, docs/upgrade.md):
 *
 * - `--check` lists what the upgrade would remove, can't convert, or leaves
 *   to the application, and changes nothing;
 * - without an option, it converts the data, in resumable batches, then
 *   removes orphan rows and the usages of models that no longer exist, and
 *   adds the foreign keys;
 * - `--config` rewrites a 1.x `config/mediatheque.php` in the 2.0 shape,
 *   with only the application's overrides;
 * - `--cleanup` drops the 1.x `metadatas` table once the data is converted;
 * - `--checksums` computes the checksums of the stored files that have
 *   none, which 1.x never stored, reading each file once (#220);
 * - `--references` rewrites the references to media by id that the
 *   application stored in its JSON columns, with `--check` or the conversion.
 *
 * @internal
 */
#[AsCommand(name: 'mediatheque:upgrade')]
class UpgradeCommand extends Command
{
    use ConfirmableTrait;

    protected $signature = 'mediatheque:upgrade
                            {--check : List what the upgrade would change or can\'t convert, and change nothing}
                            {--config : Rewrite config/mediatheque.php in the 2.0 shape, with only your overrides}
                            {--cleanup : Drop the 1.x metadatas table, once the converted data is checked}
                            {--checksums : Compute the checksums of the stored files that have none, reading each file once}
                            {--batch=500 : The number of rows converted in each transaction}
                            {--media-morph=* : Another morph type that 1.x rows use for media}
                            {--file-morph=* : Another morph type that 1.x rows use for files}
                            {--references=* : A JSON column (table.column) whose references to media by id (media://12) are rewritten to their uid}
                            {--reference-key=* : The schemes of those references (default: media and medias)}
                            {--reference-path=* : Only rewrite the references of a --references column at these paths (table.column.blocks.*.media)}
                            {--accept-missing-owner-type=* : A morph type whose usages are removed even when none of its models exists}
                            {--accept-unknown-morphs : Convert although metadata of morph types neither media nor files would not be copied}
                            {--accept-json-data-columns : Rewrite --references in columns that a model casts with laravel-json-data\'s JsonDataCast}
                            {--force : Run without asking for confirmation}';

    protected $description = 'Convert the mediatheque 1.x data to 2.0';

    public function handle(MediathequeConfig $config, Filesystem $files): int
    {
        $modes = array_keys(array_filter(['check' => $this->option('check'), 'config' => $this->option('config'), 'cleanup' => $this->option('cleanup'), 'checksums' => $this->option('checksums')]));
        if (count($modes) > 1) {
            $this->components->error(sprintf('--%s can\'t be combined: run one at a time.', implode(' and --', $modes)));

            return self::FAILURE;
        }

        if (($this->option('config') || $this->option('cleanup') || $this->option('checksums')) && ($this->strings('references') !== [] || $this->strings('reference-path') !== [])) {
            $this->components->error('--references runs with --check or the conversion.');

            return self::FAILURE;
        }

        if ($this->option('config')) {
            return $this->rewriteConfig($files);
        }

        $tables = LegacyTables::make($this->strings('media-morph'), $this->strings('file-morph'));

        $batch = filter_var($this->option('batch'), FILTER_VALIDATE_INT);
        if (! is_int($batch) || $batch < 1) {
            $this->components->error('--batch is a positive number of rows.');

            return self::FAILURE;
        }

        $references = $this->references($tables, $batch);
        if ($references === null) {
            return self::FAILURE;
        }

        if ($this->option('check')) {
            return $this->check($tables, $config, $files, $references, new OwnerlessUsages($tables->db, $tables->table('medias_pivot'), $batch));
        }

        $converter = new Converter($tables, $config, $batch);

        $missing = $converter->missingColumns();
        if ($missing !== []) {
            $this->components->error('The 2.0 columns are missing ('.implode(', ', array_slice($missing, 0, 3)).(count($missing) > 3 ? '…' : '').'): run `php artisan mediatheque:install --upgrade`, then `php artisan migrate`.');

            return self::FAILURE;
        }

        if ($this->option('cleanup')) {
            return $this->cleanup($tables, $converter, $config);
        }

        if ($this->option('checksums')) {
            return $this->checksums($converter);
        }

        $unknown = (new Inspector($tables, $config))->unknownMetadataTypes();
        if ($unknown !== [] && ! $this->option('accept-unknown-morphs')) {
            $this->components->error('The metadata of these morph types is neither media\'s nor files\', and would not be copied: '.implode(', ', array_map(fn (string $type, int $count) => sprintf('%s (%d rows)', $type, $count), array_keys($unknown), $unknown)).'. Pass the types 1.x used for media or files with --media-morph or --file-morph, or --accept-unknown-morphs to convert without that metadata.');

            return self::FAILURE;
        }

        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        return $this->convert($converter, $tables, $references, new OwnerlessUsages($tables->db, $tables->table('medias_pivot'), $batch));
    }

    /**
     * The rewriter and the columns of `--references`, or null when one can't
     * be rewritten.
     *
     * @param  int<1, max>  $batch
     * @return array{0: ReferenceRewriter, 1: list<array{0: string, 1: string, 2: list<string>|null}>}|null
     */
    private function references(LegacyTables $tables, int $batch): ?array
    {
        $keys = $this->strings('reference-key');
        $rewriter = new ReferenceRewriter($tables, $keys !== [] ? $keys : ReferenceRewriter::KEYS, $batch);
        $columns = [];

        foreach (array_unique($this->strings('references')) as $option) {
            $column = ReferenceRewriter::parse($option);
            $invalid = $column === null ? sprintf('--references takes a table and a JSON column, as table.column: "%s" isn\'t one.', $option) : $rewriter->invalid(...$column);
            if ($invalid !== null || $column === null) {
                $this->components->error((string) $invalid);

                return null;
            }
            $columns[] = $column;
        }

        $paths = $this->referencePaths($columns);
        if ($paths === null) {
            return null;
        }

        return $this->withoutJsonDataColumns($columns)
            ? [$rewriter, array_map(fn (array $column) => [$column[0], $column[1], $paths[$column[0].'.'.$column[1]] ?? null], $columns)]
            : null;
    }

    /**
     * A path in a column, as `--reference-path` takes it.
     */
    private function referencePath(string $table, string $column, string $path): string
    {
        return $table.'.'.$column.($path === '' ? '' : '.'.$path);
    }

    /**
     * The path patterns of `--reference-path` by `table.column`, or null when
     * one doesn't name a column of `--references` (#195).
     *
     * @param  list<array{0: string, 1: string}>  $columns
     * @return array<string, list<string>>|null
     */
    private function referencePaths(array $columns): ?array
    {
        $names = array_map(fn (array $column) => $column[0].'.'.$column[1], $columns);
        $paths = [];

        foreach (array_unique($this->strings('reference-path')) as $option) {
            $path = ReferenceRewriter::parsePath($option);
            if ($path === null || ! in_array($path[0].'.'.$path[1], $names, true)) {
                $this->components->error(sprintf('--reference-path takes a column of --references and a path in it, as table.column.blocks.*.media: "%s" isn\'t one.', $option));

                return null;
            }

            $paths[$path[0].'.'.$path[1]][] = $path[2];
        }

        return $paths;
    }

    /**
     * Whether `--references` leaves alone the columns that `laravel-json-data`
     * manages, whose references `json-data:rewrite-references` rewrites by the
     * models' declarations and the key the front ends read (#189).
     *
     * @param  list<array{0: string, 1: string}>  $columns
     */
    private function withoutJsonDataColumns(array $columns): bool
    {
        if ($columns === [] || ! JsonDataColumns::installed()) {
            return true;
        }

        $managed = JsonDataColumns::in(app_path('Models'));
        $found = [];
        foreach ($columns as [$table, $column]) {
            if (isset($managed[$table.'.'.$column])) {
                $found[] = sprintf('%s.%s (%s)', $table, $column, $managed[$table.'.'.$column]);
            }
        }

        if ($found === []) {
            $this->components->warn('laravel-json-data is installed: rewrite the references of the columns that its JsonDataCast casts with `json-data:rewrite-references` (and `folklore:upgrade` on laravel-folklore), not --references. No model of app/Models casts '.implode(', ', array_map(fn (array $column) => $column[0].'.'.$column[1], $columns)).' with it.');

            return true;
        }

        if ($this->option('accept-json-data-columns')) {
            $this->components->warn('These columns are cast with laravel-json-data\'s JsonDataCast, and rewritten anyway: '.implode(', ', $found).'.');

            return true;
        }

        $this->components->error('These columns are cast with laravel-json-data\'s JsonDataCast: '.implode(', ', $found).'. Rewrite their references with `json-data:rewrite-references`, which follows the models\' declarations (on laravel-folklore, `folklore:upgrade` first), or pass --accept-json-data-columns to rewrite every reference by id in them, at any path.');

        return false;
    }

    /**
     * @param  array{0: ReferenceRewriter, 1: list<array{0: string, 1: string, 2: list<string>|null}>}  $references
     */
    private function rewriteReferences(array $references, bool $check): void
    {
        [$rewriter, $columns] = $references;
        if ($columns === []) {
            return;
        }

        $this->newLine();
        $this->components->info($check ? 'References to media by id, rewritten to their uid by the conversion' : 'References to media by id, rewritten to their uid');

        foreach ($columns as [$table, $column, $paths]) {
            $count = $check ? $rewriter->inspect($table, $column, $paths) : $rewriter->rewrite($table, $column, $paths);
            $this->components->twoColumnDetail($table.'.'.$column, sprintf('%d references in %d rows%s', $count->references, $count->rows, $check ? '' : ' rewritten'));
            // The paths, to compare with what the application declares
            if ($check) {
                foreach ($count->paths as $path => $references) {
                    $this->components->twoColumnDetail('  '.$this->referencePath($table, $column, $path), (string) $references);
                }
            }
            if ($count->outside !== []) {
                $this->components->warn(sprintf('%s.%s has references outside --reference-path, left as they are: %s', $table, $column, implode(', ', array_map(fn (string $path, int $references) => sprintf('%s (%d)', $this->referencePath($table, $column, $path), $references), array_keys($count->outside), $count->outside))));
            }
            if ($count->missing !== []) {
                $this->components->warn(sprintf('%s.%s refers to media that don\'t exist, left as they are: %s', $table, $column, implode(', ', $count->missing)));
            }
        }
    }

    /**
     * @param  array{0: ReferenceRewriter, 1: list<array{0: string, 1: string, 2: list<string>|null}>}  $references
     */
    private function check(LegacyTables $tables, MediathequeConfig $config, Filesystem $files, array $references, OwnerlessUsages $usages): int
    {
        $this->rewriteReferences($references, true);

        $report = (new Inspector($tables, $config))->inspect();

        $this->components->info('Media are recognized by these morph types: '.implode(', ', $tables->mediaTypes).'; files by: '.implode(', ', $tables->fileTypes).'.');

        $legacy = $this->legacyConfig($files);
        $conflicts = $legacy !== null ? LegacyConfig::convert($legacy, $this->applicationDisks())->conflicts : [];
        foreach ($conflicts as $conflict) {
            $this->components->warn($conflict);
        }

        $ownerless = $usages->inspect();

        if ($report->isClean() && $ownerless['missing'] === [] && $ownerless['unverifiable'] === [] && $ownerless['unresolved'] === []) {
            $this->components->info($conflicts === [] ? 'Nothing to remove, and nothing the upgrade can\'t convert.' : 'Nothing to remove in the database, and nothing the upgrade can\'t convert.');

            return self::SUCCESS;
        }

        $this->section('Orphan rows, removed by the upgrade (they block the foreign keys)', array_filter($report->orphans));
        $this->ownerlessUsages($ownerless, true);

        foreach ($report->unknownMorphTypes as $table => $types) {
            $this->section(sprintf('Rows of %s on models that are neither media nor files, not converted: pass their type with --media-morph or --file-morph if they are', $tables->table($table)), $types);
        }

        if ($report->unreadableDefinitions > 0) {
            $this->section('Runs whose serialized definition can\'t be read: their renditions are read from their jobs', ['runs' => $report->unreadableDefinitions]);
        }

        $this->section('1.x jobs with no 2.0 operation, kept in the history of their runs: give a pipeline that needs one a custom operation', $report->jobsWithoutOperation, 'runs');
        $this->section('Handles that break the 2.0 rule (a letter, then letters, digits, "_" and "-"): rename those renditions', self::labels($report->invalidHandles, '(none)'), 'files');
        $this->section('Files attached to models other than media, left as they are: 2.0 attaches files to media only', $report->filesOnOtherModels, 'rows');

        if ($report->filesWithoutSource > 0) {
            $this->section($report->defaultSource !== ''
                ? sprintf('Files without a source, which 1.x stored on its default source: they get "%s", the disk of that name', $report->defaultSource)
                : 'Files without a source, which 1.x stored on its default source: set `source` in config/mediatheque.php, or they keep none and get no URL', ['files' => $report->filesWithoutSource]);
        }

        if ($report->filesOfSeveralMedia > 0) {
            $this->section('Files attached to several media: each goes to the first', ['files' => $report->filesOfSeveralMedia]);
        }

        if ($report->typesWithoutRenditions !== []) {
            $this->newLine();
            $this->components->warn('Media whose type has no 2.0 renditions, or fewer than in 1.x: their files are kept');
            foreach ($report->typesWithoutRenditions as $type => $without) {
                $this->components->twoColumnDetail(sprintf('%s (%d media)', $type, $without['count']), $without['reason']);
            }
        }

        return self::SUCCESS;
    }

    /**
     * @param  array{0: ReferenceRewriter, 1: list<array{0: string, 1: string, 2: list<string>|null}>}  $references
     */
    private function convert(Converter $converter, LegacyTables $tables, array $references, OwnerlessUsages $usages): int
    {
        $this->components->twoColumnDetail('Files without a source: the default source', $converter->fillSources().' given "'.$tables->defaultSource().'"');
        $this->components->twoColumnDetail('Files: media, handles and metadata', $converter->convertFiles().' converted');
        $this->components->twoColumnDetail('Media: uid, status and metadata', $converter->convertMedia().' converted');
        $this->components->twoColumnDetail('Runs: statuses and JSON definitions', $converter->convertRuns().' converted');

        foreach ($converter->removeOrphans() as $table => $count) {
            $this->components->twoColumnDetail('Orphan rows of '.$table, $count.' removed');
        }
        $this->ownerlessUsages($usages->remove($this->strings('accept-missing-owner-type')), false);

        $keys = $converter->addForeignKeys();
        $this->components->twoColumnDetail('Foreign keys', $keys !== [] ? implode(', ', $keys) : 'added already');

        if ($converter->convertDefinitionColumn()) {
            $this->components->twoColumnDetail('Definitions of runs', 'JSON column');
        }

        if (! $converter->isComplete()) {
            $this->components->warn('Some rows are left to convert: run the command again.');

            return self::FAILURE;
        }

        $this->rewriteReferences($references, false);

        $this->components->info('The 1.x data is converted. Compute the checksums of its files with `php artisan mediatheque:upgrade --checksums`, which reads each file once: image URLs need them. Check the data, then drop the 1.x metadatas table with `php artisan mediatheque:upgrade --cleanup`.');

        return self::SUCCESS;
    }

    private function checksums(Converter $converter): int
    {
        $result = $converter->fillChecksums($this->laravel->make(LocalFiles::class));
        $this->components->twoColumnDetail('Files without a checksum', $result['computed'].' computed');

        if ($result['failed'] !== []) {
            $this->components->warn(sprintf('%d files can\'t be read from their disk, and keep no checksum: their images get no URL. Restore them, or check their source, then run the command again.', count($result['failed'])));
            foreach (array_slice($result['failed'], 0, 20, true) as $file => $error) {
                $this->components->twoColumnDetail($file, $error);
            }

            return self::FAILURE;
        }

        $this->components->info('Every stored file has a checksum.');

        return self::SUCCESS;
    }

    private function cleanup(LegacyTables $tables, Converter $converter, MediathequeConfig $config): int
    {
        if (! $converter->isComplete()) {
            $this->components->error('Some rows are not converted yet: run `php artisan mediatheque:upgrade` first.');

            return self::FAILURE;
        }

        if (! $tables->hasTable('metadatas')) {
            $this->components->info('The 1.x metadatas table is dropped already.');

            return self::SUCCESS;
        }

        $uncopied = (new Inspector($tables, $config))->uncopiedMetadata();
        if ($uncopied !== []) {
            $this->components->error(sprintf('%s holds metadata that no converted media or file has: dropping it would lose it.', $tables->table('metadatas')));
            foreach ($uncopied as $reason => $count) {
                $this->components->twoColumnDetail('Rows '.$reason, (string) $count);
            }
            $this->components->info('Convert their models first (--media-morph, --file-morph), or delete those rows yourself once you no longer need them.');

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->confirm(sprintf('Drop the table %s? Its data was copied to the metadata columns.', $tables->table('metadatas')))) {
            return self::FAILURE;
        }

        $tables->db->getSchemaBuilder()->drop($tables->table('metadatas'));
        $this->components->info(sprintf('Dropped %s.', $tables->table('metadatas')));

        return self::SUCCESS;
    }

    /**
     * Rewrite `config/mediatheque.php` in the 2.0 shape, with only the
     * application's overrides. The 1.x file is kept next to it, with a name
     * Laravel doesn't load. The file is read with the defaults of its
     * `env()` calls, and the keys it converts keep reading their variable:
     * the rewritten file is loaded by every environment, not only this one.
     */
    private function rewriteConfig(Filesystem $files): int
    {
        $path = $this->laravel->configPath('mediatheque.php');

        if (! $files->exists($path)) {
            $this->components->error('There is no config/mediatheque.php: the package defaults apply.');

            return self::FAILURE;
        }

        try {
            // As written, not as this machine's environment makes it
            $file = LegacyConfigFile::read($path);
        } catch (RuntimeException) {
            $this->components->error('config/mediatheque.php doesn\'t return an array.');

            return self::FAILURE;
        }

        if (! LegacyConfig::isLegacy($file->config)) {
            $this->components->info('config/mediatheque.php has the 2.0 shape already.');

            return self::SUCCESS;
        }

        $disks = $this->applicationDisks();
        $conversion = LegacyConfig::convert($file->config, $disks, $file->env);

        // Disks are compared with config/filesystems.php as this machine
        // reads it: the 1.x sources too, as --check and the boot do
        $live = require $path;
        $conflicts = is_array($live) ? LegacyConfig::convert($live, $disks)->conflicts : $conversion->conflicts;
        $notices = array_values(array_unique([...$conflicts, ...array_diff($conversion->notices, $conversion->conflicts)]));
        $backup = $path.'.1x.bak';
        $files->copy($path, $backup);
        $files->put($path, $conversion->toPhp());

        $this->components->info('Rewrote config/mediatheque.php. The 1.x file is in config/mediatheque.php.1x.bak.');

        foreach ($notices as $notice) {
            $this->components->warn($notice);
        }

        if ($conversion->unmappedOptions !== []) {
            $this->components->warn(sprintf('These options of 1.x jobs have no 2.0 option, and are dropped: %s. Check the renditions of the rewritten file (%s).', implode(', ', $conversion->unmappedOptions), Docs::UPGRADE));
        }

        $unread = array_values(array_diff($file->variables, $conversion->env));
        if ($unread !== []) {
            $this->components->warn(sprintf('The 1.x file read these environment variables, which the rewritten one doesn\'t: %s. Their keys are dropped, or written with the default of their env() call.', implode(', ', $unread)));
        }

        if ($file->code !== []) {
            $this->components->warn('These lines of the 1.x file read this machine, not the file: the values they gave are written as they are here. Check them in the rewritten file and the disks below.');
            foreach ($file->code as $line => $code) {
                $this->components->twoColumnDetail('config/mediatheque.php.1x.bak:'.$line, $code);
            }
        }

        if ($conversion->disks !== []) {
            $this->components->warn('2.0 stores files on Laravel disks: add these disks to config/filesystems.php, which 1.x sources defined. They are printed with values, not the env() calls of the 1.x sources: write an env() call again where environments differ.');
            $this->line($conversion->disksToPhp());
        }

        return self::SUCCESS;
    }

    /**
     * The disks of config/filesystems.php, without those the package added
     * for the 1.x sources when it booted with a 1.x config: the rewritten
     * file has no 1.x sources, so they are disks to add.
     *
     * @return array<array-key, mixed>
     */
    private function applicationDisks(): array
    {
        $disks = $this->laravel->make('config')->get('filesystems.disks', []);
        $disks = is_array($disks) ? $disks : [];

        if ($this->laravel->bound(ConfigConversion::class)) {
            $booted = $this->laravel->make(ConfigConversion::class);
            foreach ($booted->disks as $name => $disk) {
                if (($disks[$name] ?? null) === $disk) {
                    unset($disks[$name]);
                }
            }
        }

        return $disks;
    }

    /**
     * The application's config file, when it has the 1.x shape.
     *
     * @return array<array-key, mixed>|null
     */
    private function legacyConfig(Filesystem $files): ?array
    {
        $path = $this->laravel->configPath('mediatheque.php');
        $config = $files->exists($path) ? require $path : null;

        return is_array($config) && LegacyConfig::isLegacy($config) ? $config : null;
    }

    /**
     * The usages of models that no longer exist, which 1.x `HasMedias` kept
     * (#149): they would keep their media in use for ever. By morph type,
     * out of the type's rows, so a type whose class no longer holds the
     * models that wrote them stands out.
     *
     * @param  array{missing: array<string, int>, rows: array<string, int>, refused: list<string>, unverifiable: array<string, int>, unresolved: array<string, int>}  $usages
     */
    private function ownerlessUsages(array $usages, bool $check): void
    {
        if ($check && $usages['missing'] !== []) {
            $this->newLine();
            $this->components->warn('Usages of models that no longer exist: they keep their media in use, and the upgrade removes them, except those of a type none of whose models exists');
        }

        foreach ($usages['missing'] as $type => $count) {
            $of = sprintf('%d of %d rows', $count, $usages['rows'][$type] ?? $count);
            $refused = in_array($type, $usages['refused'], true);
            $this->components->twoColumnDetail(
                $check ? $type : 'Usages of '.$type.' whose model no longer exists',
                match (true) {
                    $refused => ($check ? $of.', left' : 'left').': --accept-missing-owner-type='.$type,
                    $check => $of,
                    default => $of.' removed',
                },
            );
        }

        if (! $check && $usages['missing'] === []) {
            $this->components->twoColumnDetail('Usages of models that no longer exist', '0 removed');
        }

        if ($usages['refused'] !== []) {
            $this->components->warn('No model exists for any usage of '.implode(', ', $usages['refused']).': check that the type still names the models that wrote them (a morph alias given to another model, a key that changed), then pass --accept-missing-owner-type with it to remove them.');
        }

        $this->section('Usages whose ids the model\'s key can\'t hold (the type may name another model now), left as they are', $usages['unverifiable'], 'rows');
        $this->section('Usages of morph types that are no model, left as they are: delete their rows of medias_pivot yourself if their models are gone', $usages['unresolved'], 'rows');
    }

    /**
     * @param  array<string, int>  $rows
     */
    private function section(string $title, array $rows, string $unit = ''): void
    {
        if ($rows === []) {
            return;
        }

        $this->newLine();
        $this->components->warn($title);
        foreach ($rows as $label => $count) {
            $this->components->twoColumnDetail($label, trim($count.' '.$unit));
        }
    }

    /**
     * @param  array<string, int>  $rows
     * @return array<string, int>
     */
    private static function labels(array $rows, string $empty): array
    {
        $labeled = [];
        foreach ($rows as $label => $count) {
            $labeled[$label === '' ? $empty : $label] = $count;
        }

        return $labeled;
    }

    /**
     * @return list<string>
     */
    private function strings(string $option): array
    {
        $values = $this->option($option);

        return is_array($values) ? array_values(array_filter($values, fn (mixed $value) => is_string($value) && $value !== '')) : [];
    }
}

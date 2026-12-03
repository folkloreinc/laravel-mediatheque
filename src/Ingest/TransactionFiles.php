<?php

namespace Folklore\Mediatheque\Ingest;

use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Throwable;

/**
 * Deletes the files stored inside a database transaction when that
 * transaction, or one that encloses it, rolls back: an application's own,
 * or a test's (#182).
 *
 * Each file is kept with the transaction level its rows belong to. A commit
 * moves it to the enclosing level, and it is forgotten once the outermost
 * transaction commits. A rollback below its level deletes it. It follows the
 * connection's transaction events rather than Laravel's `afterRollBack()`:
 * Laravel 12 drops the rollback callbacks of a nested transaction that
 * committed when the transaction enclosing it rolls back.
 *
 * @internal
 */
class TransactionFiles
{
    /** @var array<string, list<array{level: int, filesystem: Filesystem, path: string, keep: (Closure(): bool)|null}>> */
    private array $files = [];

    public function __construct(
        private readonly ExceptionHandler $exceptions,
    ) {}

    /**
     * Deletes the file if the transaction the connection is in rolls back,
     * or one that encloses it. Outside a transaction, the file stays.
     *
     * @param  (Closure(): bool)|null  $keep  Asked after the rollback: true keeps the file
     */
    public function deleteOnRollBack(ConnectionInterface $connection, Filesystem $filesystem, string $path, ?Closure $keep = null): void
    {
        $level = $connection->transactionLevel();
        if (! $connection instanceof Connection || $level === 0) {
            return;
        }

        $this->files[(string) $connection->getName()][] = ['level' => $level, 'filesystem' => $filesystem, 'path' => $path, 'keep' => $keep];
    }

    public function committed(TransactionCommitted $event): void
    {
        $name = (string) $event->connectionName;
        if (! isset($this->files[$name])) {
            return;
        }

        $level = $event->connection->transactionLevel();
        $files = [];
        foreach ($this->files[$name] as $file) {
            if ($level > 0) {
                $files[] = ['level' => min($file['level'], $level)] + $file;
            }
        }

        $this->keep($name, $files);
    }

    public function rolledBack(TransactionRolledBack $event): void
    {
        $name = (string) $event->connectionName;
        if (! isset($this->files[$name])) {
            return;
        }

        $level = $event->connection->transactionLevel();
        $files = [];
        foreach ($this->files[$name] as $file) {
            if ($file['level'] <= $level) {
                $files[] = $file;

                continue;
            }

            try {
                if ($file['keep'] === null || ! ($file['keep'])()) {
                    $file['filesystem']->delete($file['path']);
                }
            } catch (Throwable $exception) {
                // The application's rollback goes on: the file stays, as it would have
                $this->exceptions->report($exception);
            }
        }

        $this->keep($name, $files);
    }

    /**
     * @param  list<array{level: int, filesystem: Filesystem, path: string, keep: (Closure(): bool)|null}>  $files
     */
    private function keep(string $connection, array $files): void
    {
        if ($files === []) {
            unset($this->files[$connection]);
        } else {
            $this->files[$connection] = $files;
        }
    }
}

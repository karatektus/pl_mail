<?php

declare(strict_types=1);

namespace App\Service\Ai\Job;

use App\Domain\Model\AiJob;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Where AI jobs live while somebody waits for them (#946).
 *
 * A database-backed cache pool, so the web process that answers `AiJob/get`
 * sees what the process running the job wrote, whichever FrankenPHP thread
 * that was. Keyed by user as well as id, so an id guessed or leaked from
 * another person's app finds nothing.
 */
final readonly class AiJobStore
{
    /**
     * An hour: past the longest a model call is allowed to take (a full
     * summary waits fifteen minutes), with room to read the answer after.
     */
    public const int LIFETIME_SECONDS = 3600;

    public function __construct(
        #[Autowire(service: 'app.ai_jobs')]
        private CacheItemPoolInterface $pool,
    ) {
    }

    public function find(int $userId, string $id): ?AiJob
    {
        if (1 !== preg_match('/^[a-f0-9]{24}$/', $id)) {
            return null;
        }

        $item = $this->pool->getItem(self::key($userId, $id));

        if (false === $item->isHit()) {
            return null;
        }

        $job = $item->get();

        return $job instanceof AiJob ? $job : null;
    }

    public function save(AiJob $job): void
    {
        $item = $this->pool->getItem(self::key($job->userId, $job->id));
        $item->set($job);
        $item->expiresAfter(self::LIFETIME_SECONDS);

        $this->pool->save($item);
    }

    public function exists(int $userId, string $id): bool
    {
        return $this->pool->hasItem(self::key($userId, $id));
    }

    public function delete(int $userId, string $id): bool
    {
        if (false === $this->exists($userId, $id)) {
            return false;
        }

        return $this->pool->deleteItem(self::key($userId, $id));
    }

    public static function newId(): string
    {
        return bin2hex(random_bytes(12));
    }

    private static function key(int $userId, string $id): string
    {
        return sprintf('ai_job.%d.%s', $userId, $id);
    }
}

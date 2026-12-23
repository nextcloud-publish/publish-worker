<?php

declare(strict_types=1);

namespace App\Messenger;

use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineReceivedStamp;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;

/**
 * Fails a build whose worker died, so the crash uses up one of its attempts.
 * The queue hands such a message out again after redeliver_timeout, unchanged: without this check a build that
 * kills its worker, e.g. by running out of memory, would do so forever.
 * It counts the deliveries in a header of the queued message. A retry is a new message without that header.
 *
 * @param Connection $connection The connection to publish's database.
 */
final class CrashedBuildMiddleware implements MiddlewareInterface
{
    /** The header that holds how often the queue handed the message out. */
    private const DELIVERIES = 'X-Deliveries';

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /**
     * Counts the delivery of a message from the queue and passes the message on when it is the first.
     *
     * @param Envelope $envelope The message.
     * @param StackInterface $stack The middlewares that follow.
     * @return Envelope the envelope the next middleware returned
     * @throws \RuntimeException if a worker already took this message and died
     */
    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $received = $envelope->last(DoctrineReceivedStamp::class);

        if ($received === null) {
            return $stack->next()->handle($envelope, $stack);
        }

        $deliveries = $this->countDelivery($received->getId());

        // A worker removes every message it finishes, so a second delivery means the first worker died.
        if ($deliveries > 1) {
            throw new \RuntimeException('The worker stopped during the build.');
        }

        return $stack->next()->handle($envelope, $stack);
    }

    /**
     * Adds one to the delivery count of a queued message.
     * It is stored before the build starts, so it outlives the worker.
     *
     * @param string $id The message's id in messenger_messages.
     * @return int number of deliveries, including this one
     */
    private function countDelivery(string $id): int
    {
        /** @var string $json */
        $json = $this->connection->fetchOne('SELECT headers FROM messenger_messages WHERE id = ?', [$id]);
        /** @var array{'X-Deliveries'?: int, ...} $headers */
        $headers = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        $deliveries = ($headers[self::DELIVERIES] ?? 0) + 1;
        $headers[self::DELIVERIES] = $deliveries;

        $this->connection->update('messenger_messages', ['headers' => json_encode($headers, JSON_THROW_ON_ERROR)], ['id' => $id]);

        return $deliveries;
    }
}

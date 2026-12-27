<?php

declare(strict_types=1);

namespace App\Tests\Messenger;

use App\Message\BuildJob;
use App\Message\BuildOperation;
use App\Message\BuildFailureHandler;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\NoHandlerForMessageException;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;
use Symfony\Component\Messenger\Stamp\ConsumedByWorkerStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Covers the retry budget the container actually built, rather than the YAML describing it.
 *
 * InMemoryTransportFactory discards the whole options array; CrashedBuildMiddlewareTest covers those with Postgres.
 */
final class MessengerConfigTest extends KernelTestCase
{
    /** One retry, so two build attempts. Must match messenger.yaml. */
    private const MAX_RETRIES = 1;

    /**
     * Boots the kernel and returns the builds transport's retry strategy.
     *
     * @return RetryStrategyInterface the strategy the container built
     */
    private function strategy(): RetryStrategyInterface
    {
        self::bootKernel();

        /** @var RetryStrategyInterface $strategy */
        $strategy = self::getContainer()->get('test.retry_strategy.builds');

        return $strategy;
    }

    /**
     * Wraps a BuildJob in an envelope that has already been redelivered $retryCount times.
     *
     * @param int $retryCount The number of retries to record on the envelope.
     * @return Envelope the envelope at that retry count
     */
    private function envelopeAtRetry(int $retryCount): Envelope
    {
        $job = new BuildJob(
            build_id: '16ef078ad37fd894',
            static_site_id: '11f5b798-6f34-4951-ad8b-bfd623ded5c2',
            operation: BuildOperation::Create,
            slug: 'demo-site',
            content_download_url: 'https://cloud.example.org/export.tar.gz',
            callback_status_url: 'https://cloud.example.org/status',
            created_at: '2026-09-17T10:00:00+00:00',
            title: 'My Team Handbook',
        );

        return $retryCount === 0
            ? new Envelope($job)
            : new Envelope($job, [new RedeliveryStamp($retryCount)]);
    }

    /**
     * Every delivery builds, so one retry is the whole budget.
     * The second failure leaves willRetry() false, which is what makes BuildFailureHandler treat it as the outcome.
     */
    public function testTheTransportRedeliversExactlyOnce(): void
    {
        $strategy = $this->strategy();

        self::assertTrue($strategy->isRetryable($this->envelopeAtRetry(0)), 'a first failure must be retried');
        self::assertFalse(
            $strategy->isRetryable($this->envelopeAtRetry(self::MAX_RETRIES)),
            'the second failure is terminal -- BuildFailureHandler reports it',
        );
    }

    /** Exact equality holds only because jitter is 0, so this pins that setting as well as the delay. */
    public function testTheOnlyBackoffIsFifteenSeconds(): void
    {
        self::assertSame(15_000, $this->strategy()->getWaitingTime($this->envelopeAtRetry(0)));
    }

    /** The when@test override applied, so no test reaches a real queue by accident. */
    public function testTheBuildsTransportIsInMemoryUnderTest(): void
    {
        self::bootKernel();

        self::assertInstanceOf(
            InMemoryTransport::class,
            self::getContainer()->get('messenger.transport.builds'),
        );
    }

    /**
     * Without this subscriber registered, a build that runs out of attempts is never reported: the handler reports only success.
     * Autoconfiguration is what tags it, so this catches a services.yaml that stopped autoconfiguring as well as a missing class.
     */
    public function testTheFailureReporterIsSubscribedToTheWorkerEvent(): void
    {
        self::bootKernel();

        $listeners = self::getContainer()
            ->get('event_dispatcher')
            ->getListeners(WorkerMessageFailedEvent::class);

        $classes = array_map(
            static fn (callable $l): string => get_debug_type(\is_array($l) ? $l[0] : $l),
            $listeners,
        );

        self::assertContains(BuildFailureHandler::class, $classes);
    }

    /**
     * A message the worker received passes every middleware of the bus and reaches the handler lookup.
     * The kernel tests otherwise never run the middleware stack a consumed message runs: an ORM-only
     * middleware such as doctrine_ping_connection failed every build in the dev stack while the suite stayed green.
     */
    public function testTheBusLetsAReceivedMessageThroughToTheHandlers(): void
    {
        self::bootKernel();
        $bus = self::getContainer()->get('messenger.bus.default');

        // No handler takes a stdClass, so getting this far is the proof.
        $this->expectException(NoHandlerForMessageException::class);
        $bus->dispatch(new Envelope(new \stdClass(), [new ReceivedStamp('builds'), new ConsumedByWorkerStamp()]));
    }
}

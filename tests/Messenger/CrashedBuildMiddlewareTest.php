<?php

declare(strict_types=1);

namespace App\Tests\Messenger;

use App\Message\BuildJob;
use App\Message\BuildOperation;
use App\Messenger\CrashedBuildMiddleware;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\StackMiddleware;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportFactoryInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Symfony\Component\Yaml\Yaml;

/**
 * Covers App\Messenger\CrashedBuildMiddleware with the Postgres queue of config/packages/messenger.yaml, in publish_worker_test.
 * The test kernel replaces that transport with in-memory://, so this builds it from the file.
 */
#[Group('database')]
final class CrashedBuildMiddlewareTest extends KernelTestCase
{
    private Connection $connection;
    private TransportInterface $transport;

    protected function setUp(): void
    {
        $container = self::getContainer();
        $this->connection = $container->get(Connection::class);
        $this->connection->executeStatement('DROP TABLE IF EXISTS messenger_messages');
        $this->connection->executeStatement((string) file_get_contents(__DIR__ . '/../fixtures/messenger_messages.sql'));

        /** @var array{framework: array{messenger: array{transports: array{builds: array{dsn: string, serializer: string, options: array<string, mixed>}}}}} $config */
        $config = Yaml::parseFile(\dirname(__DIR__, 2) . '/config/packages/messenger.yaml');
        $builds = $config['framework']['messenger']['transports']['builds'];

        /** @var TransportFactoryInterface<TransportInterface> $factory */
        $factory = $container->get('messenger.transport_factory');
        /** @var SerializerInterface $serializer */
        $serializer = $container->get($builds['serializer']);
        $this->transport = $factory->createTransport($builds['dsn'], $builds['options'], $serializer);

        $this->transport->send(new Envelope(new BuildJob(
            build_id: '0199a1b2-3c4d-7e5f-8a9b-0c1d2e3f4a5b',
            static_site_id: '11f5b798-6f34-4951-ad8b-bfd623ded5c2',
            operation: BuildOperation::Create,
            slug: 'demo-site',
            callback_status_url: 'https://cloud.example.org/status',
            created_at: '2026-12-22T10:00:00+00:00',
            content_download_url: 'https://cloud.example.org/export.tar.gz',
            title: 'My Team Handbook',
        )));
    }

    /**
     * Takes the next message off the queue.
     *
     * @return ?Envelope the message, null when none is due
     */
    private function receive(): ?Envelope
    {
        return [...$this->transport->get()][0] ?? null;
    }

    /**
     * Runs the middleware on $envelope, with nothing behind it.
     *
     * @param Envelope $envelope The message.
     * @return void
     */
    private function handle(Envelope $envelope): void
    {
        (new CrashedBuildMiddleware($this->connection))->handle($envelope, new StackMiddleware());
    }

    /**
     * Handles the queued message as a worker that dies: no ack, and no keepalive for longer than redeliver_timeout.
     *
     * @return void
     */
    private function crashDuringTheBuild(): void
    {
        $envelope = $this->receive();
        self::assertNotNull($envelope);
        $this->handle($envelope);
        $this->connection->executeStatement("UPDATE messenger_messages SET delivered_at = delivered_at - interval '121 seconds'");
    }

    public function testARunningBuildIsNotHandedOutAgain(): void
    {
        $envelope = $this->receive();
        self::assertNotNull($envelope);
        $this->handle($envelope);

        self::assertNull($this->receive());
    }

    public function testABuildWhoseWorkerDiedFails(): void
    {
        $this->crashDuringTheBuild();
        $envelope = $this->receive();
        self::assertNotNull($envelope, 'the message must come back after redeliver_timeout');
        self::assertInstanceOf(BuildJob::class, $envelope->getMessage());

        $this->expectExceptionObject(new \RuntimeException('The worker stopped during the build.'));
        $this->handle($envelope);
    }

    /** SendFailedMessageForRetryListener sends the envelope it received again, so the count must not travel with it. */
    public function testTheRetryOfACrashedBuildIsNotTakenForACrash(): void
    {
        $this->crashDuringTheBuild();
        $crashed = $this->receive();
        self::assertNotNull($crashed);
        $this->transport->send($crashed);
        $this->transport->ack($crashed);

        $retry = $this->receive();
        self::assertNotNull($retry);
        $this->handle($retry);

        self::assertSame(1, $this->connection->fetchOne("SELECT (headers::jsonb ->> 'X-Deliveries')::int FROM messenger_messages"));
    }

    public function testTheBusRunsTheMiddleware(): void
    {
        $this->crashDuringTheBuild();
        $envelope = $this->receive();
        self::assertNotNull($envelope);

        $this->expectExceptionMessage('The worker stopped during the build.');
        self::getContainer()->get(MessageBusInterface::class)->dispatch($envelope->with(new ReceivedStamp('builds')));
    }
}

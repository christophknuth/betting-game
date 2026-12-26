<?php

declare(strict_types=1);

namespace BettingGame\Infrastructure\DI;

use BettingGame\Application\Clock\Timetable;
use BettingGame\Application\Command;
use BettingGame\Application\Import\ImportSchedule;
use BettingGame\Application\Import\LotteryResults;
use BettingGame\Application\Notification\ComposeMail;
use BettingGame\Application\Notification\Mailer;
use BettingGame\Application\Notification\MailSettings;
use BettingGame\Application\Notification\NotificationQueue;
use BettingGame\Application\Notification\SendNotifications;
use BettingGame\Application\Projection\ProjectionManager;
use BettingGame\Application\Query;
use BettingGame\Domain\Repository\CommandLogRepositoryInterface;
use BettingGame\Domain\Repository\ProjectionStateRepositoryInterface;
use BettingGame\Domain\Repository\BetPeriodRepositoryInterface;
use BettingGame\Domain\Repository\BetRowRepositoryInterface;
use BettingGame\Domain\Repository\DrawImportRepositoryInterface;
use BettingGame\Domain\Repository\DrawRepositoryInterface;
use BettingGame\Domain\Repository\EventStoreInterface;
use BettingGame\Domain\Repository\FeeRepositoryInterface;
use BettingGame\Domain\Repository\NotificationRepositoryInterface;
use BettingGame\Domain\Repository\ParticipantContactRepositoryInterface;
use BettingGame\Domain\Repository\ParticipantRepositoryInterface;
use BettingGame\Domain\Repository\TicketRepositoryInterface;
use BettingGame\Domain\Repository\TippYearRepositoryInterface;
use BettingGame\Infrastructure\Auth\AuthMiddleware;
use BettingGame\Infrastructure\Auth\CurlFetcher;
use BettingGame\Infrastructure\Auth\KeycloakKeys;
use BettingGame\Infrastructure\Auth\KeycloakService;
use BettingGame\Infrastructure\Auth\KeySource;
use BettingGame\Infrastructure\Auth\StaticKeys;
use BettingGame\Infrastructure\Auth\TokenVerifier;
use BettingGame\Infrastructure\Cache\FileCache;
use BettingGame\Infrastructure\Config\Config;
use BettingGame\Infrastructure\EventStore\PdoEventStore;
use BettingGame\Infrastructure\Logging\LoggerFactory;
use BettingGame\Infrastructure\Lottery\LottoHessen;
use BettingGame\Infrastructure\Mail\SmtpMailer;
use BettingGame\Infrastructure\Persistence\BetPeriodRepository;
use BettingGame\Infrastructure\Persistence\BetRowRepository;
use BettingGame\Infrastructure\Persistence\CommandLogRepository;
use BettingGame\Infrastructure\Persistence\Db;
use BettingGame\Infrastructure\Persistence\PdoTransaction;
use BettingGame\Infrastructure\Persistence\ProjectionStateRepository;
use BettingGame\Infrastructure\Projection;
use BettingGame\Infrastructure\Persistence\DrawImportRepository;
use BettingGame\Infrastructure\Persistence\DrawRepository;
use BettingGame\Infrastructure\Persistence\FeeRepository;
use BettingGame\Infrastructure\Persistence\NotificationRepository;
use BettingGame\Infrastructure\Persistence\ParticipantContactRepository;
use BettingGame\Infrastructure\Persistence\ParticipantRepository;
use BettingGame\Infrastructure\Persistence\TicketRepository;
use BettingGame\Infrastructure\Persistence\TippYearRepository;
use BettingGame\Presentation\Console\ClockRun;
use BettingGame\Presentation\Console\DrawImportRun;
use BettingGame\Presentation\Console\TurnOfYearRun;
use BettingGame\Presentation\Controller;
use BettingGame\Presentation\Controller\HealthController;
use BettingGame\Presentation\Http\ErrorMapper;
use BettingGame\Presentation\Http\Kernel;
use BettingGame\Presentation\Router\Router;
use DI\ContainerBuilder;
use PDO;
use Psr\Container\ContainerInterface as PsrContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;

final class Container
{
    /**
     * @param array<string, mixed> $config
     */
    public static function build(array $config): PsrContainerInterface
    {
        $settings = new Config($config);
        $builder = new ContainerBuilder();

        if ($settings->bool('production')) {
            $builder->enableCompilation(__DIR__ . '/../../../var/cache');
            $builder->enableDefinitionCache();
        }

        $builder->addDefinitions([
            // The raw configuration as a container entry, so the factories
            // below can *resolve* it instead of capturing it.
            //
            // This is not a style preference. PHP-DI cannot compile a closure
            // that imports a variable with `use`, and compilation is precisely
            // what `production` switches on a few lines above - so every
            // factory written as `function () use ($settings)` made
            // APP_ENV=production fail at bootstrap with "Cannot compile
            // closures which import variables using the `use` keyword". A
            // plain array compiles; a bound variable does not.
            'config' => $config,

            Config::class => static function (PsrContainerInterface $c): Config {
                /** @var array<string, mixed> $raw */
                $raw = $c->get('config');

                return new Config($raw);
            },

            // Database
            PDO::class => static function (PsrContainerInterface $c): PDO {
                $settings = $c->get(Config::class);
                assert($settings instanceof Config);

                $dsn = sprintf(
                    'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
                    $settings->string('db.host', 'localhost'),
                    $settings->int('db.port', 3306),
                    $settings->string('db.database', 'betting_game')
                );

                return new PDO(
                    $dsn,
                    $settings->string('db.username', 'root'),
                    $settings->string('db.password', ''),
                    [
                        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                        PDO::ATTR_EMULATE_PREPARES => false,
                    ]
                );
            },

            // PSR-3: Logger Interface
            LoggerInterface::class => static function (PsrContainerInterface $c): LoggerInterface {
                $settings = $c->get(Config::class);
                assert($settings instanceof Config);

                return LoggerFactory::createApplicationLogger(
                    $settings->string('environment', 'development')
                );
            },

            // PSR-16: Simple Cache Interface
            CacheInterface::class => static function (PsrContainerInterface $c): CacheInterface {
                $settings = $c->get(Config::class);
                assert($settings instanceof Config);

                if ($settings->string('cache.driver', 'file') === 'redis' && extension_loaded('redis')) {
                    return new \BettingGame\Infrastructure\Cache\RedisCache(
                        host: $settings->string('cache.redis.host', '127.0.0.1'),
                        port: $settings->int('cache.redis.port', 6379),
                        prefix: 'betting_game:',
                        defaultTtl: $settings->int('cache.ttl', 3600),
                        password: $settings->nullableString('cache.redis.password')
                    );
                }

                return new FileCache(
                    cacheDir: $settings->nullableString('cache.path'),
                    defaultTtl: $settings->int('cache.ttl', 3600)
                );
            },

            // Where the public signing keys come from. A statically configured
            // key set wins when there is one, so a deployment that cannot reach
            // Keycloak at request time still verifies signatures rather than
            // falling back to trusting the token.
            KeySource::class => static function (PsrContainerInterface $c): KeySource {
                $settings = $c->get(Config::class);
                assert($settings instanceof Config);

                $configured = $settings->nullableString('keycloak.jwks');

                if ($configured !== null && trim($configured) !== '') {
                    return StaticKeys::from($configured);
                }

                $cache = $c->get(CacheInterface::class);
                assert($cache instanceof CacheInterface);

                return new KeycloakKeys(
                    jwksUrl: $settings->string('keycloak.jwks_url'),
                    fetcher: new CurlFetcher(),
                    cache: $cache,
                    ttlSeconds: $settings->int('keycloak.jwks_ttl', 300)
                );
            },

            TokenVerifier::class => static function (PsrContainerInterface $c): TokenVerifier {
                $settings = $c->get(Config::class);
                assert($settings instanceof Config);

                $keys = $c->get(KeySource::class);
                assert($keys instanceof KeySource);

                return new TokenVerifier(
                    keys: $keys,
                    issuer: $settings->string('keycloak.issuer'),
                    audience: $settings->nullableString('keycloak.audience'),
                    leewaySeconds: $settings->int('keycloak.leeway', 30)
                );
            },

            // Keycloak Service
            KeycloakService::class => static function (PsrContainerInterface $c): KeycloakService {
                $settings = $c->get(Config::class);
                assert($settings instanceof Config);

                $verifier = $c->get(TokenVerifier::class);
                assert($verifier instanceof TokenVerifier);

                return new KeycloakService(
                    verifier: $verifier,
                    keycloakUrl: $settings->string('keycloak.url', 'http://keycloak:8080'),
                    realm: $settings->string('keycloak.realm', 'betting-game')
                );
            },

            AuthMiddleware::class => \DI\autowire(),

            // Typed PDO wrapper used by every repository
            Db::class => \DI\autowire(),

            // One commit per command, for the handlers that write more than one
            // thing. Autowired onto the same Db the repositories hold - on a
            // connection of its own it would enclose nothing.
            Command\Transaction::class => \DI\autowire(PdoTransaction::class),

            // Filled by the Kernel, read by the event store - one instance
            Command\CommandContext::class => \DI\autowire(),

            // Event Store
            EventStoreInterface::class => \DI\autowire(PdoEventStore::class),

            // Domain Repositories
            ParticipantRepositoryInterface::class => \DI\autowire(ParticipantRepository::class),
            ParticipantContactRepositoryInterface::class => \DI\autowire(ParticipantContactRepository::class),
            TippYearRepositoryInterface::class => \DI\autowire(TippYearRepository::class),
            BetPeriodRepositoryInterface::class => \DI\autowire(BetPeriodRepository::class),
            BetRowRepositoryInterface::class => \DI\autowire(BetRowRepository::class),
            TicketRepositoryInterface::class => \DI\autowire(TicketRepository::class),
            DrawRepositoryInterface::class => \DI\autowire(DrawRepository::class),
            DrawImportRepositoryInterface::class => \DI\autowire(DrawImportRepository::class),
            FeeRepositoryInterface::class => \DI\autowire(FeeRepository::class),
            CommandLogRepositoryInterface::class => \DI\autowire(CommandLogRepository::class),
            NotificationRepositoryInterface::class => \DI\autowire(NotificationRepository::class),
            ProjectionStateRepositoryInterface::class => \DI\autowire(ProjectionStateRepository::class),

            // Projections (OPS-04). The manager takes every projector, so a new
            // read model only has to be added to this list.
            ProjectionManager::class => static function (PsrContainerInterface $c): ProjectionManager {
                $db = $c->get(Db::class);
                $eventStore = $c->get(EventStoreInterface::class);
                $state = $c->get(ProjectionStateRepositoryInterface::class);

                if (
                    !$db instanceof Db
                    || !$eventStore instanceof EventStoreInterface
                    || !$state instanceof ProjectionStateRepositoryInterface
                ) {
                    throw new ContainerException('Cannot build the projection manager');
                }

                return new ProjectionManager($eventStore, $state, [
                    new Projection\ParticipantProjector($db),
                    new Projection\TippYearProjector($db),
                    new Projection\BetPeriodProjector($db),
                    new Projection\BetRowProjector($db),
                    new Projection\TicketProjector($db),
                    new Projection\DrawProjector($db),
                    new Projection\FeeProjector($db),
                ]);
            },

            // Command handlers - autowired from the repository interfaces above
            Command\AddMemberHandler::class => \DI\autowire(),
            Command\AssignBetRowHandler::class => \DI\autowire(),
            Command\AssignSuccessorHandler::class => \DI\autowire(),
            Command\BookDrawWinnings::class => \DI\autowire(),
            Command\ChangeParticipantStatusHandler::class => \DI\autowire(),
            Command\ChangeTippYearStatusHandler::class => \DI\autowire(),
            Command\CreateBetPeriodHandler::class => \DI\autowire(),
            Command\CreateParticipantHandler::class => \DI\autowire(),
            Command\CreateTippYearHandler::class => \DI\autowire(),
            Command\DistributePayoutHandler::class => \DI\autowire(),
            Command\EvaluateDrawRows::class => \DI\autowire(),
            Command\RecordDrawHandler::class => \DI\autowire(),
            Command\CorrectDrawHandler::class => \DI\autowire(),
            Command\CorrectPayoutHandler::class => \DI\autowire(),
            Command\CorrectTicketHandler::class => \DI\autowire(),
            Command\RecordDrawWinningsHandler::class => \DI\autowire(),
            Command\RecordFeePaymentHandler::class => \DI\autowire(),
            Command\RegisterParticipantHandler::class => \DI\autowire(),
            Command\RenameParticipantHandler::class => \DI\autowire(),
            Command\SetParticipantEmailHandler::class => \DI\autowire(),
            Command\SettleOpenFees::class => \DI\autowire(),
            Command\SubmitTicketHandler::class => \DI\autowire(),
            Command\TurnOfYearHandler::class => \DI\autowire(),

            // Query handlers
            Query\GetBetPeriodsHandler::class => \DI\autowire(),
            Query\GetBetRowHandler::class => \DI\autowire(),
            Query\GetDrawQuotesHandler::class => \DI\autowire(),
            Query\GetDrawsHandler::class => \DI\autowire(),
            Query\GetFeesHandler::class => \DI\autowire(),
            Query\GetMembershipsHandler::class => \DI\autowire(),
            Query\GetMyRegistrationHandler::class => \DI\autowire(),
            Query\GetParticipantFeesHandler::class => \DI\autowire(),
            Query\GetParticipantsHandler::class => \DI\autowire(),
            Query\GetPayoutHandler::class => \DI\autowire(),
            Query\GetPayoutShareHandler::class => \DI\autowire(),
            Query\GetPeriodBetRowsHandler::class => \DI\autowire(),
            Query\GetTicketsHandler::class => \DI\autowire(),
            Query\GetTippYearsHandler::class => \DI\autowire(),
            Query\GetCommandStatusHandler::class => \DI\autowire(),
            Query\GetAuditTrailHandler::class => \DI\autowire(),

            // Controllers
            HealthController::class => \DI\autowire(),
            Controller\ParticipantController::class => \DI\autowire(),
            Controller\RegistrationController::class => \DI\autowire(),
            Controller\TippYearController::class => \DI\autowire(),
            Controller\AdminBetRowController::class => \DI\autowire(),
            Controller\AdminDrawController::class => \DI\autowire(),
            Controller\AdminFeeController::class => \DI\autowire(),
            Controller\AdminParticipantController::class => \DI\autowire(),
            Controller\AdminTicketController::class => \DI\autowire(),
            Controller\AdminTippYearController::class => \DI\autowire(),
            Controller\CommandStatusController::class => \DI\autowire(),
            Controller\AdminOperationsController::class => \DI\autowire(),

            // HTTP
            Router::class => \DI\autowire(),

            // Only debug builds put an exception message in a 500 response.
            //
            // Written long-hand rather than as `fn () => new ErrorMapper(...)`:
            // an arrow function captures the outer scope implicitly, which the
            // compiler rejects exactly like an explicit `use` - and being
            // invisible, it is the one that survives a search for `use (`.
            ErrorMapper::class => static function (PsrContainerInterface $c): ErrorMapper {
                $settings = $c->get(Config::class);
                assert($settings instanceof Config);

                return new ErrorMapper($settings->bool('debug'));
            },

            Kernel::class => \DI\autowire(),

            // B-32: where draws are fetched from, and when
            LotteryResults::class => static function (PsrContainerInterface $c): LotteryResults {
                $settings = $c->get(Config::class);
                assert($settings instanceof Config);

                return new LottoHessen(new CurlFetcher(), $settings->string('lottery.url'));
            },
            ImportSchedule::class => static function (PsrContainerInterface $c): ImportSchedule {
                $settings = $c->get(Config::class);
                assert($settings instanceof Config);

                return new ImportSchedule(
                    $settings->string('lottery.numbers_at', '20:30'),
                    $settings->string('lottery.quotes_at', '12:00')
                );
            },

            // B-34: mails. The handlers and the Kernel share one queue, which is
            // how the Kernel learns that a command left something to send.
            NotificationQueue::class => static function (PsrContainerInterface $c): NotificationQueue {
                $settings = $c->get(Config::class);
                assert($settings instanceof Config);

                $notifications = $c->get(NotificationRepositoryInterface::class);
                assert($notifications instanceof NotificationRepositoryInterface);

                return new NotificationQueue($notifications, $settings->bool('mail.enabled'));
            },
            MailSettings::class => static function (PsrContainerInterface $c): MailSettings {
                $settings = $c->get(Config::class);
                assert($settings instanceof Config);

                return new MailSettings(
                    $settings->string('mail.administrators'),
                    $settings->nullableString('app_url')
                );
            },
            ComposeMail::class => \DI\autowire(),
            Mailer::class => static function (PsrContainerInterface $c): Mailer {
                $settings = $c->get(Config::class);
                assert($settings instanceof Config);

                return new SmtpMailer($settings->string('mail.dsn'), $settings->string('mail.from'));
            },
            SendNotifications::class => \DI\autowire(),

            // The clock's ways in (B-20, B-32), beside HTTP's
            TurnOfYearRun::class => \DI\autowire(),
            DrawImportRun::class => \DI\autowire(),

            // Both ask for the import only where it is switched on. Its schedule
            // refuses a time that is none, and a typo in a setting nobody uses
            // must not keep a tipp year from ending.
            Timetable::class => static function (PsrContainerInterface $c): Timetable {
                $settings = $c->get(Config::class);
                assert($settings instanceof Config);

                $schedule = $settings->bool('lottery.import') ? $c->get(ImportSchedule::class) : null;
                assert($schedule === null || $schedule instanceof ImportSchedule);

                return new Timetable($schedule);
            },
            ClockRun::class => static function (PsrContainerInterface $c): ClockRun {
                $settings = $c->get(Config::class);
                assert($settings instanceof Config);

                $turnOfYear = $c->get(TurnOfYearRun::class);
                assert($turnOfYear instanceof TurnOfYearRun);

                $imports = $settings->bool('lottery.import') ? $c->get(DrawImportRun::class) : null;
                assert($imports === null || $imports instanceof DrawImportRun);

                $mails = $settings->bool('mail.enabled') ? $c->get(SendNotifications::class) : null;
                assert($mails === null || $mails instanceof SendNotifications);

                return new ClockRun($turnOfYear, $imports, $mails);
            },
        ]);

        return new PsrContainer($builder->build());
    }
}

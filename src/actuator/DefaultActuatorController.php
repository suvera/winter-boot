<?php
declare(strict_types=1);

namespace dev\winterframework\actuator;

use dev\winterframework\resilience\circuitbreaker\CircuitBreakerMode;
use dev\winterframework\resilience\circuitbreaker\CircuitBreakerRegistry;
use dev\winterframework\core\context\WinterTable;
use dev\winterframework\task\scheduling\ScheduledRunOutcome;
use dev\winterframework\task\scheduling\ScheduledTaskDefinition;
use dev\winterframework\task\scheduling\ScheduledTaskRegistry;
use dev\winterframework\actuator\stereotype\HealthInformer;
use dev\winterframework\actuator\stereotype\InfoInformer;
use dev\winterframework\core\context\ApplicationContext;
use dev\winterframework\core\context\ApplicationContextData;
use dev\winterframework\core\context\WinterBeanProviderContext;
use dev\winterframework\core\context\WinterServer;
use dev\winterframework\core\System;
use dev\winterframework\core\web\DispatcherServlet;
use dev\winterframework\core\web\route\RequestMappingRegistry;
use dev\winterframework\io\kv\KvTemplate;
use dev\winterframework\io\metrics\prometheus\PrometheusMetricRegistry;
use dev\winterframework\io\process\ProcessUtil;
use dev\winterframework\io\queue\QueueSharedTemplate;
use dev\winterframework\reflection\ReflectionUtil;
use dev\winterframework\reflection\support\ParameterType;
use dev\winterframework\stereotype\RestController;
use dev\winterframework\stereotype\web\RequestMapping;
use dev\winterframework\stereotype\web\RequestParam;
use dev\winterframework\web\http\HttpStatus;
use dev\winterframework\web\http\ResponseEntity;
use dev\winterframework\web\MediaType;
use Prometheus\RenderTextFormat;

#[RestController]
class DefaultActuatorController implements ActuatorController {

    /** @noinspection PhpPropertyOnlyWrittenInspection */
    public function __construct(
        private ApplicationContextData $ctxData,
        private ApplicationContext $appCtx,
        private RequestMappingRegistry $requestMapping,
        private DispatcherServlet $dispatcherServlet,
    ) {
    }

    public function getBeans(): ResponseEntity {
        $resp = ResponseEntity::ok()->withContentType(MediaType::APPLICATION_JSON);

        /** @var WinterBeanProviderContext $beanProvider */
        $beanProvider = $this->ctxData->getBeanProvider();

        $result = [];
        if (method_exists($beanProvider, 'getBeanClassFactory')) {
            $result = array_keys($beanProvider->getBeanClassFactory());
        }

        $resp->setBody($result);
        return $resp;
    }

    public function getConfigProps(): ResponseEntity {
        $resp = ResponseEntity::ok()->withContentType(MediaType::APPLICATION_JSON);

        $result = ActuatorEndPoints::maskSensitive($this->ctxData->getPropertyContext()->getAll());

        $resp->setBody($result);
        return $resp;
    }

    public function getEnv(): ResponseEntity {
        $resp = ResponseEntity::ok()->withContentType(MediaType::APPLICATION_JSON);

        $result = ActuatorEndPoints::maskSensitive(System::getEnv());

        $resp->setBody($result);
        return $resp;
    }

    public function getHealth(): ResponseEntity {
        $resp = ResponseEntity::ok()->withContentType(MediaType::APPLICATION_JSON);
        $health = Health::up();

        $array = $this->ctxData->getResources()->getClassesByAttribute(HealthInformer::class);
        foreach ($array as $classResource) {
            /** @var HealthIndicator $bean */
            $bean = $this->appCtx->beanByClass($classResource->getClass()->getName());

            $health = $bean->health();
            if ($health->getStatus() !== Status::UP) {
                break;
            }
        }

        $resp->setBody($health);
        $resp->withStatus(self::healthHttpStatus($health->getStatus()));
        return $resp;
    }

    /**
     * Probes and load balancers read only the status code: DOWN and
     * OUT_OF_SERVICE answer 503, everything else 200 (Spring Boot's mapping).
     */
    public static function healthHttpStatus(?string $status): HttpStatus {
        return match ($status) {
            Status::DOWN, Status::OUT_OF_SERVICE => HttpStatus::$SERVICE_UNAVAILABLE,
            default => HttpStatus::$OK,
        };
    }

    public function getInfo(): ResponseEntity {
        $resp = ResponseEntity::ok()->withContentType(MediaType::APPLICATION_JSON);

        $info = new InfoBuilder();
        $array = $this->ctxData->getResources()->getClassesByAttribute(InfoInformer::class);
        foreach ($array as $classResource) {
            /** @var InfoContributor $bean */
            $bean = $this->appCtx->beanByClass($classResource->getClass()->getName());

            $bean->contribute($info);
        }

        $resp->setBody($info);
        return $resp;
    }

    public function getMappings(): ResponseEntity {
        $resp = ResponseEntity::ok()->withContentType(MediaType::APPLICATION_JSON);

        $result = $this->requestMapping->getAll();

        $arr = [];
        foreach ($result as $mapping) {
            /** @var RequestMapping $mapping */
            if ($mapping->isRestController()) {
                continue;
            }

            $reqBody = $mapping->getRequestBody();
            $bodyType = null;
            if ($reqBody) {
                $bodyType = $reqBody->getVariableType();
                if ($bodyType !== 'string') {
                    $bodyType = ReflectionUtil::classToPropertiesTemplate($bodyType);
                }
            }
            $reqParams = $mapping->getRequestParams();
            $params = [];
            foreach ($reqParams as $reqParam) {
                /** @var RequestParam $reqParam */
                $params[$reqParam->name] = implode('|', $reqParam->getVariableType()->getNames());
            }

            $retType = ParameterType::fromType($mapping->getRefOwner()->getReturnType());

            foreach ($mapping->getUriPaths() as $uriPath) {
                $normalized = $uriPath->getRaw();

                $arr[] = [
                    'path' => $normalized,
                    'method' => array_values($mapping->method),
                    'name' => $mapping->name,
                    'consumes' => $mapping->consumes,
                    'produces' => $mapping->produces,
                    'version' => $mapping->getApiVersion() !== null ? (string)$mapping->getApiVersion() : null,
                    'request' => [
                        'body' => $bodyType,
                        'params' => $params
                    ],
                    'response' => implode('|', $retType->getNames())
                ];
            }
        }

        $resp->setBody([
            'total' => count($arr),
            'mappings' => $arr
        ]);
        return $resp;
    }

    public function getPrometheus(): ResponseEntity {
        $resp = ResponseEntity::ok()->withContentType(RenderTextFormat::MIME_TYPE);

        /** @var PrometheusMetricRegistry $reg */
        $reg = $this->appCtx->beanByClass(PrometheusMetricRegistry::class);

        $resp->setBody($reg->getFormatted());
        return $resp;
    }

    /** Not on ActuatorController (custom implementations stay valid): the routes always use this class. */
    public function getCircuitBreakers(): ResponseEntity {
        $resp = ResponseEntity::ok()->withContentType(MediaType::APPLICATION_JSON);
        $resp->setBody(self::circuitBreakersBody(CircuitBreakerRegistry::of($this->appCtx)) ?: '{}');
        return $resp;
    }

    /**
     * Per breaker: state, scope, the window's counts and rates, and the
     * settings that decide them. Names only, no request data.
     */
    public static function circuitBreakersBody(?CircuitBreakerRegistry $registry): array {
        $out = [];
        foreach ($registry?->all() ?? [] as $name => $h) {
            $s = $h->snapshot();
            $c = $h->getConfig();
            $out[$name] = [
                'state' => $s->state->name,
                'scope' => strtolower($registry->scopeOf($name)->name),
                'mode' => $c->mode->name,
                'calls' => $s->calls,
                'failureRate' => round($s->failureRate(), 1),
                'slowCallRate' => round($s->slowRate(), 1),
                'failureRateThreshold' => $c->failureRateThreshold,
                'minimumCalls' => $c->minimumCalls,
                'openSeconds' => $c->openSeconds,
            ] + ($c->mode === CircuitBreakerMode::ADAPTIVE ? ['refused' => $s->rejected] : []);
        }
        ksort($out);
        return $out;
    }

    public function getScheduledTasks(): ResponseEntity {
        $resp = ResponseEntity::ok()->withContentType(MediaType::APPLICATION_JSON);
        /** @var WinterServer $wServer */
        $wServer = $this->appCtx->beanByClass(WinterServer::class);
        $registry = $this->appCtx->hasBeanByClass(ScheduledTaskRegistry::class)
            ? $this->appCtx->beanByClass(ScheduledTaskRegistry::class) : null;

        $resp->setBody(self::scheduledTasksBody($wServer->getScheduledTables(), $registry) ?: '{}');
        return $resp;
    }

    /**
     * The scheduledtasks body: one bucket per trigger kind (fixedDelay,
     * fixedRate, cron (2.4+)), rows joined with their definitions. Shows the
     * lock manager bean name and lock name, never store details.
     *
     * @param array<int|string, WinterTable> $tables
     */
    public static function scheduledTasksBody(array $tables, ?ScheduledTaskRegistry $registry): array {
        $arr = [];
        foreach ($tables as $workerId => $table) {
            // WinterTable is not iterable: before 2.4 this loop never ran and the endpoint answered {}.
            foreach ($table->getTable() as $id => $row) {
                $def = $registry?->get((int)($row['taskId'] ?? 0));
                $kind = (int)($row['kind'] ?? 0);
                $bucket = 'custom';
                $interval = 0;
                if ($kind === ScheduledTaskDefinition::KIND_CRON) {
                    $bucket = 'cron';
                } else if ($row['fixedDelay'] > 0) {
                    $bucket = 'fixedDelay';
                    $interval = $row['fixedDelay'];
                } else if ($row['fixedRate'] > 0) {
                    $bucket = 'fixedRate';
                    $interval = $row['fixedRate'];
                }
                $outcome = ScheduledRunOutcome::tryFrom((int)($row['lastOutcome'] ?? 0));
                $entry = [
                    'runnable' => [
                        'target' => $row['className'],
                        'method' => $row['methodName']
                    ],
                    'name' => $def?->name ?? ($row['className'] . '::' . $row['methodName']),
                ];
                if ($bucket === 'cron' && $def !== null) {
                    $entry['expression'] = $def->cron->getExpression();
                    $entry['zone'] = $def->zone->getName();
                } else {
                    $entry['initialDelay'] = [];
                    $entry['interval'] = $interval;
                }
                $entry += [
                    'lastRun' => $row['lastRun'],
                    'nextRun' => $row['nextRun'],
                ];
                if ($def?->zone !== null) {
                    $entry['nextRunAt'] = (new \DateTimeImmutable('@' . $row['nextRun']))->setTimezone($def->zone)
                        ->format(DATE_ATOM);
                }
                $entry += [
                    'lastDurationMs' => (int)($row['lastDurationMs'] ?? 0),
                    'lastOutcome' => $outcome?->label(),
                    'runs' => (int)($row['runs'] ?? 0),
                    'failures' => (int)($row['failures'] ?? 0),
                    'skipped' => (int)($row['skipped'] ?? 0),
                    'lockedOut' => (int)($row['lockedOut'] ?? 0),
                    'inProgress' => $row['inProgress'],
                    'onePodOnly' => $def?->onePodOnly ?? false,
                ];
                if ($def?->onePodOnly) {
                    $entry['lockName'] = $def->lockName;
                    $entry['lockManager'] = $def->lockManager;
                }
                $entry['id'] = $id;
                $entry['workerId'] = $workerId;
                $arr[$bucket][] = $entry;
            }
        }
        return $arr;
    }

    public function getHeapDump(): ResponseEntity {
        $resp = ResponseEntity::ok()->withContentType(MediaType::APPLICATION_JSON);
        /** @var WinterServer $wServer */
        $wServer = $this->appCtx->beanByClass(WinterServer::class);

        $table = $wServer->getPidManager()->getPidTable();
        $arr = [];

        foreach ($table as $id => $row) {

            $bucket = ProcessUtil::getProcessTypeName($row['type']);
            $pid = intval($row['pid']);

            if (!isset($arr[$bucket])) {
                $arr[$bucket] = [];
            }

            $info = [
                'pid' => $pid,
                'winterId' => $id
            ];

            $pi = ProcessUtil::getPidInfo($pid);
            if ($pi) {
                $info = array_merge($info, $pi->getArray());
            }

            $arr[$bucket][] = $info;
        }

        if ($this->appCtx->getPropertyInt('winter.kv.port', 0) > 0) {
            /** @var KvTemplate $tpl */
            $tpl = $this->appCtx->beanByClass(KvTemplate::class);
            $arr['kv-server-stats'] = $tpl->stats();
        }

        if ($this->appCtx->getPropertyInt('winter.queue.port', 0) > 0) {
            /** @var QueueSharedTemplate $tpl */
            $tpl = $this->appCtx->beanByClass(QueueSharedTemplate::class);
            $arr['queue-server-stats'] = $tpl->stats();
        }

        $resp->setBody($arr ?: '{}');
        return $resp;
    }


}
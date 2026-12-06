<?php
declare(strict_types=1);

namespace dev\winterframework\task\scheduling\stereotype;

use Attribute;
use dev\winterframework\core\context\PropertyContext;
use dev\winterframework\exception\AnnotationException;
use dev\winterframework\exception\builtin\WinterValueError;
use dev\winterframework\exception\code\CronError;
use dev\winterframework\reflection\ref\RefMethod;
use dev\winterframework\reflection\ReflectionUtil;
use dev\winterframework\reflection\support\StereoTypeValidations;
use dev\winterframework\stereotype\StereoType;
use dev\winterframework\task\scheduling\cron\CronExpression;
use dev\winterframework\task\scheduling\cron\InvalidCronExpressionException;
use dev\winterframework\task\scheduling\MissedRun;
use dev\winterframework\task\scheduling\ScheduledTaskDefinition;
use dev\winterframework\task\scheduling\SchedulingDefaults;
use dev\winterframework\type\TypeAssert;

/**
 * Runs a method in the scheduler process: at a fixed rate, with a fixed
 * delay (seconds), or on a cron expression in a time zone (2.4+). With
 * onePodOnly (2.4+) each fire runs on one pod of the cluster.
 * New parameters are appended, so positional uses are unchanged.
 */
#[Attribute(Attribute::TARGET_METHOD)]
class Scheduled implements StereoType {
    use StereoTypeValidations;

    public function __construct(
        public int $fixedDelay = 0,
        public string $fixedDelayString = '',
        public int $fixedRate = 0,
        public string $fixedRateString = '',
        public int $initialDelay = 0,
        public string $initialDelayString = '',
        // ---- 2.4 ----
        public string $cron = '',
        public string $zone = '',
        public MissedRun $missedRun = MissedRun::SKIP,
        public int $misfireGraceSeconds = -1,
        public bool $onePodOnly = false,
        public string $lockName = '',
        public string $lockManager = '',
        public int $lockAtMostFor = 0,
        public int $lockAtLeastFor = -1,
        public string $name = '',
    ) {
    }

    public function setFixedDelay(int $value): void {
        if ($value <= 0) {
            throw new WinterValueError("cannot be set non-positive value to fixedDelay parameter "
                . "of Annotation #[Scheduled]  ")->withWinterErrorCode(CronError::INVALID_FIXED_TIMING);
        }
        $this->fixedDelay = $value;
    }

    public function setFixedRate(int $value): void {
        if ($value <= 0) {
            throw new WinterValueError("cannot be set non-positive value to fixedRate parameter "
                . "of Annotation #[Scheduled]  ")->withWinterErrorCode(CronError::INVALID_FIXED_TIMING);
        }
        $this->fixedRate = $value;
    }

    public function setInitialDelay(int $value): void {
        if ($value <= 0) {
            throw new WinterValueError("cannot be set non-positive value to initialDelay parameter "
                . "of Annotation #[Scheduled]  ")->withWinterErrorCode(CronError::INVALID_FIXED_TIMING);
        }
        $this->initialDelay = $value;
    }

    private static function isPlaceholder(string $v): bool {
        return str_starts_with($v, '${') && str_ends_with($v, '}');
    }

    public function setPropertyValues(PropertyContext $prop) {
        if ($this->fixedRateString) {
            $propName = substr($this->fixedRateString, 2, -1);
            $val = $prop->getInt($propName);
            $this->setFixedRate($val);
        }
        if ($this->fixedDelayString) {
            $propName = substr($this->fixedDelayString, 2, -1);
            $val = $prop->getInt($propName);
            $this->setFixedDelay($val);
        }
        if ($this->initialDelayString) {
            $propName = substr($this->initialDelayString, 2, -1);
            $val = $prop->getInt($propName);
            $this->setInitialDelay($val);
        }
        if (self::isPlaceholder($this->cron)) {
            $name = substr($this->cron, 2, -1);
            $this->cron = trim($prop->getStr($name));
            if ($this->cron === '') {
                throw new AnnotationException("Annotation #[Scheduled] parameter 'cron': property '$name' is empty "
                    . "(use \"-\" to disable the task)")->withWinterErrorCode(CronError::INVALID_EXPRESSION);
            }
        }
        if (self::isPlaceholder($this->zone)) {
            $this->zone = trim($prop->getStr(substr($this->zone, 2, -1)));
        }
    }

    /** "-" (after placeholder resolution) disables a cron task. */
    public function isDisabled(): bool {
        return trim($this->cron) === '-';
    }

    public function init(object $ref): void {
        /** @var RefMethod $ref */
        TypeAssert::typeOf($ref, RefMethod::class);

        $stereoName = 'Scheduled';
        $where = ReflectionUtil::getFqName($ref);

        if (!extension_loaded('swoole')) {
            throw new AnnotationException("Annotation #[$stereoName] requires *swoole* extension in PHP runtime "
                . $where)->withWinterErrorCode(CronError::SWOOLE_REQUIRED);
        }

        $this->cannotBeFinalMethod($ref, $stereoName);
        $this->cannotBeConstructor($ref, $stereoName);
        $this->cannotBeAbstractMethod($ref, $stereoName);
        $this->mustBePublicMethod($ref, $stereoName);
        $this->mustHaveZeroRequiredArgument($ref, $stereoName);
        $this->cannotHaveReturn($ref, $stereoName);

        $this->validate($where);
    }

    /**
     * The checks that need no properties (doc 05 §6.1); placeholder values
     * are checked again once resolved (ScheduledTaskDefinition::fromAttribute).
     */
    public function validate(string $where): void {
        $stereoName = 'Scheduled';
        $hasCron = $this->cron !== '';
        if ($this->fixedDelay <= 0 && !$this->fixedDelayString && $this->fixedRate <= 0 && !$this->fixedRateString
            && !$hasCron) {
            throw $this->trigger("Annotation #[$stereoName] requires one of the parameters set "
                . "[fixedDelay, fixedDelayString, fixedRate, fixedRateString, cron] " . $where);
        }
        $pairs = [
            ['fixedDelay', $this->fixedDelay > 0, 'fixedDelayString', $this->fixedDelayString !== ''],
            ['fixedDelay', $this->fixedDelay > 0, 'fixedRate', $this->fixedRate > 0],
            ['fixedDelay', $this->fixedDelay > 0, 'fixedRateString', $this->fixedRateString !== ''],
            ['fixedRateString', $this->fixedRateString !== '', 'fixedRate', $this->fixedRate > 0],
            ['fixedDelayString', $this->fixedDelayString !== '', 'fixedRate', $this->fixedRate > 0],
            ['fixedRateString', $this->fixedRateString !== '', 'fixedDelayString', $this->fixedDelayString !== ''],
        ];
        foreach ($pairs as [$a, $hasA, $b, $hasB]) {
            if ($hasA && $hasB) {
                throw $this->trigger("Annotation #[$stereoName], both parameters '$a' and '$b' cannot be set at same time "
                    . $where);
            }
        }
        if ($hasCron) {
            foreach (['fixedDelay' => $this->fixedDelay > 0, 'fixedDelayString' => $this->fixedDelayString !== '',
                         'fixedRate' => $this->fixedRate > 0, 'fixedRateString' => $this->fixedRateString !== '',
                         'initialDelay' => $this->initialDelay > 0, 'initialDelayString' => $this->initialDelayString !== '']
                     as $param => $set) {
                if ($set) {
                    throw $this->trigger("Annotation #[$stereoName], parameters 'cron' and '$param' cannot be set at same time "
                        . $where);
                }
            }
            if (!self::isPlaceholder($this->cron) && !$this->isDisabled()) {
                self::parseCron($this->cron, $where);
            }
        }
        if ($this->zone !== '') {
            if (!$hasCron) {
                throw new AnnotationException("Annotation #[$stereoName], parameter 'zone' needs 'cron': "
                    . "fixed timings are zone-free " . $where)->withWinterErrorCode(CronError::INVALID_ZONE);
            }
            if (!self::isPlaceholder($this->zone)) {
                SchedulingDefaults::zone($this->zone, "Annotation #[$stereoName] parameter 'zone' of $where");
            }
        }
        if ($this->onePodOnly && ($this->fixedDelay > 0 || $this->fixedDelayString !== '')) {
            throw new AnnotationException("Annotation #[$stereoName], onePodOnly needs a cron or fixedRate trigger: "
                . "a fixed delay is measured from each pod's own last run, so pods share no fire time " . $where)
                ->withWinterErrorCode(CronError::INVALID_ONE_POD_ONLY);
        }
        if ($this->lockName !== '' && !ScheduledTaskDefinition::isValidLockName($this->lockName)) {
            throw new AnnotationException("Annotation #[$stereoName], lockName must be 1-191 characters of "
                . "[A-Za-z0-9:._-] " . $where)->withWinterErrorCode(CronError::INVALID_ONE_POD_ONLY);
        }
    }

    private function trigger(string $message): AnnotationException {
        return new AnnotationException($message)->withWinterErrorCode(CronError::INVALID_TRIGGER);
    }

    /** Parse, turning a parse error into an AnnotationException with the same code; never echoes the value. */
    public static function parseCron(string $cron, string $where): CronExpression {
        try {
            return CronExpression::parse($cron);
        } catch (InvalidCronExpressionException $e) {
            $message = "Annotation #[Scheduled] parameter 'cron' of $where: " . $e->getMessage();
            throw match ($e->getWinterErrorCode()) {
                CronError::NEVER_FIRES => new AnnotationException($message, 0, $e)
                    ->withWinterErrorCode(CronError::NEVER_FIRES),
                CronError::UNSUPPORTED_SYNTAX => new AnnotationException($message, 0, $e)
                    ->withWinterErrorCode(CronError::UNSUPPORTED_SYNTAX),
                default => new AnnotationException($message, 0, $e)
                    ->withWinterErrorCode(CronError::INVALID_EXPRESSION),
            };
        }
    }
}

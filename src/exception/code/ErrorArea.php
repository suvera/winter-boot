<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/**
 * The error-code area registry (2.4+): which repository owns each
 * WINTER-<AREA> area, the code formats, and the core enums.
 */
final class ErrorArea {
    public const string FRAMEWORK_CODE = '/^WINTER-([A-Z][A-Z0-9]{1,7})-([0-9]{4})$/';
    public const string APP_CODE = '/^(?!WINTER-|WB-)[A-Z][A-Z0-9]{1,15}(-[A-Z0-9]{1,16}){1,3}$/';
    /** Audit ids (WB-NNN, WB-2.1-NN) are never error codes. */
    public const string AUDIT_ID = '/^WB-/';

    public const string BOOT = 'winter-boot';
    public const string MODULES = 'winter-modules';
    public const string DOCTRINE = 'winter-doctrine';

    /** @var array<string, string> area => owner repository */
    public const array RESERVED = [
        'CORE' => self::BOOT, 'CONFIG' => self::BOOT, 'ATTR' => self::BOOT, 'TYPE' => self::BOOT,
        'AOP' => self::BOOT, 'WEB' => self::BOOT, 'WS' => self::BOOT, 'VALID' => self::BOOT,
        'BIND' => self::BOOT, 'XML' => self::BOOT, 'REST' => self::BOOT, 'MCP' => self::BOOT,
        'PDBC' => self::BOOT, 'TXN' => self::BOOT, 'MIGR' => self::BOOT, 'CACHE' => self::BOOT,
        'TASK' => self::BOOT, 'IO' => self::BOOT, 'LOCK' => self::BOOT, 'SESSION' => self::BOOT,
        'TELEM' => self::BOOT, 'I18N' => self::BOOT, 'APP' => self::BOOT, 'APIVER' => self::BOOT,
        'OPENAPI' => self::BOOT, 'RETRY' => self::BOOT, 'CRON' => self::BOOT, 'RATE' => self::BOOT,
        'HTTPCL' => self::BOOT, 'TEST' => self::BOOT, 'EVENT' => self::BOOT, 'DEV' => self::BOOT,
        'AI' => self::BOOT, 'FLOW' => self::BOOT,
        'SEC' => self::MODULES, 'SAML' => self::MODULES, 'SCIM' => self::MODULES,
        'REDIS' => self::MODULES, 'MEMC' => self::MODULES, 'KAFKA' => self::MODULES,
        'S3' => self::MODULES, 'SQS' => self::MODULES, 'OSRCH' => self::MODULES,
        'DTCE' => self::MODULES, 'CASS' => self::MODULES, 'ELASTIC' => self::MODULES,
        'MONGO' => self::MODULES, 'EUREKA' => self::MODULES, 'MEMDB' => self::MODULES,
        'DOCTR' => self::DOCTRINE,
    ];

    /** @var array<class-string<ErrorCode>, string> core enum => its area */
    public const array CORE_ENUMS = [
        AppError::class => 'APP', CoreError::class => 'CORE', ConfigError::class => 'CONFIG',
        AttrError::class => 'ATTR', TypeAssertError::class => 'TYPE', AopError::class => 'AOP',
        WebError::class => 'WEB', WsError::class => 'WS', ValidError::class => 'VALID',
        BindError::class => 'BIND', XmlError::class => 'XML', RestError::class => 'REST',
        McpError::class => 'MCP', PdbcError::class => 'PDBC', TxnError::class => 'TXN',
        MigrError::class => 'MIGR', CacheError::class => 'CACHE', TaskError::class => 'TASK',
        IoError::class => 'IO', LockError::class => 'LOCK', SessionError::class => 'SESSION',
        TelemError::class => 'TELEM', I18nError::class => 'I18N', RetryError::class => 'RETRY',
        CronError::class => 'CRON', RateError::class => 'RATE', HttpClError::class => 'HTTPCL', TestError::class => 'TEST',
        ApiVersionError::class => 'APIVER', OpenApiError::class => 'OPENAPI', EventError::class => 'EVENT',
        AiError::class => 'AI',
    ];

    private function __construct() {
    }
}

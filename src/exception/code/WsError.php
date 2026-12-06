<?php
declare(strict_types=1);

namespace dev\winterframework\exception\code;

/** Area WS: WebSocket. Numbers are never reused or renumbered. */
enum WsError: string implements ErrorCode {
    use ErrorCodeDefaults;

    case UNCLASSIFIED                     = 'WINTER-WS-0000';
    case NEEDS_DISPATCHER                 = 'WINTER-WS-0001';
    case INVALID_CLOSE_CODE               = 'WINTER-WS-0002';
    case INVALID_MAX_MESSAGE_SIZE         = 'WINTER-WS-0003';
    case INVALID_MAX_CONCURRENT_MESSAGES  = 'WINTER-WS-0004';
    case MAX_MESSAGE_SIZE_EXCEEDS_PACKAGE = 'WINTER-WS-0005';
    case NO_ENDPOINT                      = 'WINTER-WS-0006';
    case INVALID_HANDSHAKE                = 'WINTER-WS-0007';
    case UNSUPPORTED_VERSION              = 'WINTER-WS-0008';
    case ORIGIN_NOT_ALLOWED               = 'WINTER-WS-0009';
    case NO_HANDLER                       = 'WINTER-WS-0010';
    case INVALID_CONTROLLER_PATH          = 'WINTER-WS-0011';
    case HANDLER_NOT_IMPLEMENTED          = 'WINTER-WS-0012';

    public function template(): string {
        return match ($this) {
            self::UNCLASSIFIED => 'Unclassified WebSocket error',
            self::NEEDS_DISPATCHER => 'WebSocket support needs the DispatcherServlet',
            self::INVALID_CLOSE_CODE => 'Invalid WebSocket close code',
            self::INVALID_MAX_MESSAGE_SIZE => 'server.websocket.maxMessageSize must be a positive number of bytes',
            self::INVALID_MAX_CONCURRENT_MESSAGES => 'server.websocket.maxConcurrentMessages must be at least 1',
            self::MAX_MESSAGE_SIZE_EXCEEDS_PACKAGE => 'server.websocket.maxMessageSize exceeds server.swoole.package_max_length',
            self::NO_ENDPOINT => 'No WebSocket endpoint at this path',
            self::INVALID_HANDSHAKE => 'Invalid WebSocket handshake',
            self::UNSUPPORTED_VERSION => 'Unsupported WebSocket version',
            self::ORIGIN_NOT_ALLOWED => 'Origin not allowed',
            self::NO_HANDLER => 'No WebSocket handler for the session',
            self::INVALID_CONTROLLER_PATH => 'Invalid #[WebSocketController] path',
            self::HANDLER_NOT_IMPLEMENTED => 'A #[WebSocketController] must implement WebSocketHandler',
        };
    }
}

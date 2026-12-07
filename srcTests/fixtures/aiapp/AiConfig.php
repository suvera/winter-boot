<?php
declare(strict_types=1);

namespace winterBootTests\fixtures\aiapp;

use dev\winterframework\ai\chat\ChatModel;
use dev\winterframework\stereotype\Bean;
use dev\winterframework\stereotype\Configuration;

#[Configuration]
class AiConfig {
    #[Bean]
    public function chatModel(): ChatModel {
        return new ScriptedModel();
    }
}

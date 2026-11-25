<?php

declare(strict_types=1);

namespace Maurice\Llm;

use Maurice\Llm\Dto\ChatRequest;
use Maurice\Llm\Dto\ChatResponse;

interface LlmClientInterface
{
    /**
     * @param null|callable(string): void $onToken
     *
     * @throws LlmException
     */
    public function chat(ChatRequest $request, ?callable $onToken = null): ChatResponse;
}

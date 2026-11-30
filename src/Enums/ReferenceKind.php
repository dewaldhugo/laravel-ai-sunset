<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Enums;

/**
 * Where in the project a model reference was found.
 */
enum ReferenceKind: string
{
    /** A model named in `config/ai.php` under `providers.<name>.models.text`. */
    case ConfigModel = 'config-model';

    /** The default model of the default provider (`ai.default`). */
    case ConfigDefault = 'config-default';

    /** A model named by an attribute on an agent class, such as `#[Model('...')]`. */
    case AgentAttribute = 'agent-attribute';

    /** A model returned by `model()` or `provider()` on an agent class. */
    case AgentMethod = 'agent-method';

    /** An agent that does not name a model and so uses its provider's default. */
    case AgentDefault = 'agent-default';

    /** A model passed as an argument when an agent is called. */
    case CallSite = 'call-site';
}

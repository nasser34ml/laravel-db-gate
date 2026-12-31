<?php

namespace ThirtyFourML\DbGate\Exceptions;

use LogicException;

/** The db-gate config is wrong. Meant for the developer, never sent to an agent. */
class PolicyException extends LogicException {}

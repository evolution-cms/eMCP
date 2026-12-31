<?php

declare(strict_types=1);

namespace EvolutionCMS\eMCP\Contracts;

/**
 * Marker for tools whose call can cost the site owner money: a charge, paid API credits or
 * tokens, paid content generation, a purchase, a refund to a customer, a paid subscription or
 * another financial obligation. Receiving a payment, and reading balances, prices, invoices or
 * statistics, is not spending.
 *
 * eMCP refuses such tools unless `security.enable_spend_tools` is on and the token names the
 * spend scope (`mcp:spend` by default; the `*` of a JWT does not cover it), and hides them from
 * `tools/list` while they are disabled. Calls are marked in the audit log.
 *
 * It says nothing about the site: a tool that also changes it implements WritesSite,
 * DestructiveSite or ExecutesCode as well, and every gate applies.
 *
 * A tool that spends only in some calls may add `public static function spends(array $arguments):
 * bool`. It answers before the tool runs, so it must judge by the arguments alone and answer true
 * when it cannot tell. Without it, or when it throws, every call counts as spending.
 */
interface SpendsMoney
{
}

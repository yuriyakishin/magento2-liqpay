<?php

declare(strict_types=1);

namespace Yu\LiqPay\Plugin\Session;

use Magento\Framework\App\Request\Http;
use Magento\Framework\Session\SessionStartChecker;

/**
 * Keeps the customer's session when LiqPay sends them back with a cross-site POST.
 *
 * The browser does not send the SameSite=Lax session cookie with such a POST, so a session started there would
 * replace the customer's one. The return page answers that POST with a redirect to itself by GET instead.
 */
class SkipSessionOnReturnPost
{
    public const RETURN_PATH = 'liqpay/checkout/return';

    // the return page only, optionally after a store code and with the default action name
    private const RETURN_PATH_PATTERN = '#^/(?:[^/]+/)?liqpay/checkout/return(?:/index)?/?$#';

    public function __construct(
        private readonly Http $request,
    ) {
    }

    /**
     * Do not start a session for a POST to the LiqPay return page.
     *
     * @param SessionStartChecker $subject
     * @param bool $result
     * @return bool
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterCheck(SessionStartChecker $subject, bool $result): bool
    {
        if ($result && $this->request->isPost()
            && preg_match(self::RETURN_PATH_PATTERN, (string)$this->request->getPathInfo())
        ) {
            return false;
        }

        return $result;
    }
}

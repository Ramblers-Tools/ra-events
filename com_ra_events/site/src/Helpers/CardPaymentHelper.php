<?php

/**
 * @package    com_ra_events
 * @copyright  2026 Ramblers Tools
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * 17/12/26 RH created - optional card payment through RA Treasurer (Stripe)
 * 17/12/26 RH part payments: hasAmountDue() while anything is still to pay; balanceDue()
 */

namespace Ramblers\Component\Ra_events\Site\Helpers;

\defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Router\Route;

/**
 * Card payment is handled by RA Treasurer (com_ra_treasurer), which holds the
 * group's Stripe settings and records the payment. RA Events only decides
 * whether to offer it and shows the button, so it works the same whether or
 * not RA Treasurer is installed: without it, nothing is offered.
 *
 * These rules match RA Treasurer's CardPayment::whyNotPayable(), which checks
 * them again before taking the member to Stripe.
 */
class CardPaymentHelper {

    /**
     * True when RA Treasurer is installed with card payments switched on
     */
    public static function siteEnabled(): bool {
        if (!ComponentHelper::isEnabled('com_ra_treasurer')) {
            return false;
        }

        $params = ComponentHelper::getParams('com_ra_treasurer');

        if ((int) $params->get('stripe_enabled', 0) !== 1) {
            return false;
        }

        $mode = $params->get('stripe_mode', 'test') === 'live' ? 'live' : 'test';
        $key = trim((string) $params->get('stripe_' . $mode . '_secret_key', ''));

        $webhook = trim((string) $params->get('stripe_' . $mode . '_webhook_secret', ''));

        // Matches RA Treasurer's StripeSettings::isEnabled(): a key and a webhook secret
        return (strpos($key, 'sk_' . $mode . '_') === 0 || strpos($key, 'rk_' . $mode . '_') === 0)
                && strpos($webhook, 'whsec_') === 0;
    }

    /**
     * Can this booking be paid by card now?
     *
     * @param   object  $item  A booking with state, num_places, amount_paid, and its
     *                         event's event_date, requires_payment, card_payment_enabled, fee_per_place
     */
    public static function isPayable(object $item): bool {
        $amountPaid = $item->amount_paid ?? null;
        $today = Factory::getDate('now', Factory::getApplication()->get('offset'))->format('Y-m-d', true);

        return (int) ($item->bookable ?? 1) === 1
                && (int) ($item->requires_payment ?? 0) === 1
                && (int) ($item->card_payment_enabled ?? 0) === 1
                && (float) ($item->fee_per_place ?? 0) > 0
                && (int) ($item->state ?? 0) === 1
                && ($amountPaid === null || $amountPaid === '' || (float) $amountPaid <= 0)
                && (int) ($item->num_places ?? 0) >= 1
                && substr((string) ($item->event_date ?? ''), 0, 10) >= $today
                && self::siteEnabled();
    }

    /**
     * Should the member be told an amount is due? True for a confirmed booking on
     * a paid event with a fee set that is unpaid or part paid, whether or not card
     * payment is offered. (Card payment itself is only for an unpaid booking.)
     */
    public static function hasAmountDue(object $item): bool {
        return (int) ($item->requires_payment ?? 0) === 1
                && (float) ($item->fee_per_place ?? 0) > 0
                && (int) ($item->state ?? 0) === 1
                && (int) ($item->num_places ?? 0) >= 1
                && self::balanceDue($item) > 0;
    }

    /**
     * What is still to pay: the amount due less anything already paid, never below zero
     */
    public static function balanceDue(object $item): float {
        $paid = max(0.0, (float) ($item->amount_paid ?? 0));
        return max(0.0, round(self::amountDue($item) - $paid, 2));
    }

    /**
     * Fee per place x places, e.g. 37.5 for three places at £12.50
     */
    public static function amountDue(object $item): float {
        return round((float) $item->fee_per_place, 2) * (int) $item->num_places;
    }

    /**
     * The "Pay by card" button: a POST to RA Treasurer, which sends the member to Stripe
     */
    public static function payButton(object $item, int $menuId = 0): string {
        $action = Route::_('index.php?option=com_ra_treasurer&task=stripe.checkout');
        $html = '<form method="post" action="' . htmlspecialchars($action) . '" style="display:inline;">';
        $html .= '<input type="hidden" name="booking_id" value="' . (int) $item->id . '" />';

        if ($menuId > 0) {
            $html .= '<input type="hidden" name="Itemid" value="' . $menuId . '" />';
        }

        $html .= HTMLHelper::_('form.token');
        $html .= '<button type="submit" class="btn btn-success">';
        $html .= '<span class="fas fa-credit-card" aria-hidden="true"></span> ';
        $html .= 'Pay ' . BookingHelper::money(self::amountDue($item)) . ' by card</button>';
        $html .= '</form>';

        return $html;
    }

}

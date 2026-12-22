<?php

/**
 * @version    2.3.5
 * @package    com_ra_events
 * @author     Charlie Bigley <charlie@bigley.me.uk>
 * @copyright  2025 Charlie Bigley
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * 26/07/25 CB show count of bookings
 * 06/08/25 CB show salutation & number of bookings
 * 01/10/25 CB show future and past events organised by this user
 * 03/11/25 CB pass menu_id to helper / showBookings
 */
// No direct access
defined('_JEXEC') or die;

use \Joomla\CMS\HTML\HTMLHelper;
use \Joomla\CMS\Factory;
use \Joomla\CMS\Uri\Uri;
use \Joomla\CMS\Router\Route;
use \Joomla\CMS\Language\Text;
use Ramblers\Component\Ra_events\Site\Helpers\BookingHelper;
use Ramblers\Component\Ra_events\Site\Helpers\IceHelper;
use Ramblers\Component\Ra_tools\Site\Helpers\ToolsHelper;
use Ramblers\Component\Ra_tools\Site\Helpers\ToolsTable;

$wa = $this->document->getWebAssetManager();
$wa->useScript('keepalive')
        ->useScript('form.validate');
HTMLHelper::_('bootstrap.tooltip');

// Load admin language file
$lang = Factory::getLanguage();
$lang->load('com_ra_events', JPATH_SITE);

$toolsHelper = new Toolshelper;
$bookingHelper = new BookingHelper;
$sql = 'SELECT preferred_name from #__ra_profiles WHERE id=' . $this->user->id;
$preferred_name = $toolsHelper->getValue($sql);
echo '<h2>Hi ' . $preferred_name . '</h2>';

echo $toolsHelper->showEvents($this->user->id);

// Find events on which the user has the booked
$sql = 'SELECT e.id, e.group_code, e.event_time, e.event_date, e.title, e.bookable, ';
$sql .= 'e.max_bookings, e.requires_payment, e.requires_ice, t.description, ';
$sql .= 'b.id AS booking_id, b.state, b.amount_paid, b.num_places, e.fee_per_place ';
$sql .= 'FROM #__ra_events AS e ';
$sql .= 'INNER JOIN #__ra_bookings AS b ON b.event_id = e.id ';
$sql .= 'INNER JOIN #__ra_event_types AS t ON t.id = e.event_type_id ';
$sql .= 'WHERE b.user_id=' . $this->user->id;
$sql .= ' AND COALESCE(e.event_date_end, e.event_date) >= CURRENT_DATE';
$sql .= ' ORDER BY e.event_date DESC';
//echo "$sql<br>";
$rows = $toolsHelper->getRows($sql);
if ($rows === false) {
    echo 'Unable to load your bookings at the moment.';
    if (JDEBUG) {
        echo '<br>' . $toolsHelper->error;
    }
} elseif (count($rows) == 0) {
    echo 'You have not yet made any bookings<br>';
} else {
    echo '<h2>Events you have booked on</h2>';

    // ToolsTable echoes its header as soon as it's added, so decide up front whether
    // any of these events asks for an emergency contact before building the table.
    $anyIceRequired = false;
    foreach ($rows as $row) {
        if ($row->requires_ice == 1) {
            $anyIceRequired = true;
            break;
        }
    }
    $hasIce = false;
    if ($anyIceRequired) {
        $iceHelper = new IceHelper;
        $hasIce = !is_null($iceHelper->getForUser($this->user->id));
        if (!$hasIce) {
            $ice_link = 'index.php?option=com_ra_events&view=ice';
            echo '<div style="color: red;"><b>One or more of your bookings asks for an ';
            echo 'emergency contact, and you have not given one.</b> Please add your details on the ';
            echo $toolsHelper->buildLink($ice_link, 'My emergency contact', false);
            echo ' page.</div><br>';
        }
    }

    $toolsTable = new ToolsTable;
    $header = 'Group,Date,Event,Type,Status,Guests';
    if ($anyIceRequired) {
        $header .= ',Emergency contact';
    }
    $header .= ',Manage';
    $toolsTable->add_header($header);
    $guestModals = '';
    foreach ($rows as $row) {
        $toolsTable->add_item($row->group_code);
        $date = $row->event_time . ' ' . HTMLHelper::_('date', $row->event_date, 'D d/m/y');
        $toolsTable->add_item($date);
        $event_link = Route::_('index.php?option=com_ra_events&view=event&id=' . $row->id . '&Itemid=' . $this->menu_id);
        $toolsTable->add_item('<a href="' . $event_link . '">' . $row->title . '</a>');
        $toolsTable->add_item($row->description);
//        $toolsTable->add_item($row->max_bookings);
// $bookable, $event_id, $callback, $buttons = true
        $toolsTable->add_item(BookingHelper::showState($row->state, $row->amount_paid, $row->requires_payment, true,
                        BookingHelper::amountDueFor($row->fee_per_place, $row->num_places)));

        $guests = $bookingHelper->guestNames($row->booking_id);
        if (!empty($guests)) {
            $modalId = 'myGuestsModal' . $row->booking_id;
            $q = chr(34);
            $guestButton = '<a class=' . $q . 'ra-icon-btn ra-dark' . $q;
            $guestButton .= ' href=' . $q . '#' . $modalId . $q;
            $guestButton .= ' title=' . $q . 'Show guests' . $q;
            $guestButton .= ' data-bs-toggle=' . $q . 'modal' . $q;
            $guestButton .= ' target=' . $q . '_self' . $q . '>';
            $guestButton .= '<span class="icon-users" aria-hidden="true"></span></a>';
            $toolsTable->add_item($guestButton);

            $guestList = '<ul>';
            foreach ($guests as $guestName) {
                $guestList .= '<li>' . htmlspecialchars($guestName) . '</li>';
            }
            $guestList .= '</ul>';
            $guestModals .= HTMLHelper::_(
                    'bootstrap.renderModal',
                    $modalId,
                    array(
                        'title' => 'Your guests for ' . $row->title,
                        'height' => '50%',
                        'width' => '20%',
                        'modalWidth' => '50',
                        'bodyHeight' => '100',
                        'footer' => '<button class="btn btn-outline-primary" data-bs-dismiss="modal">Close</button>'
                    ),
                    $guestList
            );
        } else {
            $toolsTable->add_item('');
        }

        if ($anyIceRequired) {
            if ($row->requires_ice != 1) {
                $toolsTable->add_item('<i>Not needed</i>');
            } elseif ($hasIce) {
                $toolsTable->add_item('Supplied');
            } else {
                $toolsTable->add_item('<span style="color: red;"><b>Needed</b></span>');
            }
        }

        if ($row->state != -2) {
            $manage_link = 'index.php?option=com_ra_events&view=managebooking&id=' . $row->booking_id;
            $manage_link .= '&event_id=' . $row->id . '&Itemid=' . $this->menu_id;
            $toolsTable->add_item($toolsHelper->buildButton($manage_link, 'Manage My Booking', false, 'grey'));
        } else {
            $toolsTable->add_item('');
        }
        $toolsTable->generate_line();
    }
    $toolsTable->generate_table();
    echo $guestModals;
    if (count($rows) > 1) {
        echo count($rows) . ' Bookings<br>';
    }
}

//    Find past events
echo $toolsHelper->showEvents($this->user->id, 'N');
?>


<?php
/**
 * @version    2.4.0
 * @package    com_ra_events
 * @author     Charlie Bigley <charlie@bigley.me.uk>
 * @copyright  2025 Charlie Bigley
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * 16/10/25 CB show custom fields
 * 11/11/25 CB special requests
 * 11/12/26 CB guests as on the site booking form (names stored in #__ra_booking_guests);
 *             partner only for an older booking with a second person; amount paid read-only
 */
// No direct access
defined('_JEXEC') or die;

use \Joomla\CMS\HTML\HTMLHelper;
use \Joomla\CMS\Factory;
use \Joomla\CMS\Uri\Uri;
use \Joomla\CMS\Router\Route;
use \Joomla\CMS\Language\Text;
use Ramblers\Component\Ra_events\Site\Helpers\BookingHelper;

$wa = $this->document->getWebAssetManager();
$wa->useScript('keepalive')
        ->useScript('form.validate');
HTMLHelper::_('bootstrap.tooltip');
//echo 'id  ' . $this->item->id . '<br>';
?>

<form
    action="<?php echo Route::_('index.php?option=com_ra_events&layout=edit&id=' . (int) $this->item->id); ?>"
    method="post" enctype="multipart/form-data" name="adminForm" id="booking-form" class="form-validate form-horizontal">

    <?php echo HTMLHelper::_('uitab.startTabSet', 'myTab', array('active' => 'event')); ?>
    <?php
    echo HTMLHelper::_('uitab.addTab', 'myTab', 'event1', 'Details');
    echo '<div class="row-fluid">';
    echo '<div class="span10 form-horizontal">';
    echo '<fieldset class="adminform">';
    echo '<legend>Update Booking</legend>';

    echo $this->form->renderField('event_id');
    echo $this->form->renderField('user_id');
    $event = $this->event;
    $existingPlaces = !empty($this->item->id) ? (int) $this->item->num_places : 1;
    if (is_null($event)) {
        // New booking, event not chosen yet: guests and the event's own questions follow
        echo '<p class="text-muted">Choose the event and Save to add guests and any questions the event asks.</p>';
        echo '<input type="hidden" name="jform[num_places]" value="1" />';
        echo '<input type="hidden" name="jform[partner]" value="" />';
    } elseif ((int) $event->multi_guest_enabled === 1) {
        // As the site booking form: a guest count and one name per guest (outside jform)
        $existingGuests = $this->guests;
        $guestCap = max((int) $event->max_guests, count($existingGuests));
        $selected = count($existingGuests);
        echo '<input type="hidden" name="guest_form" value="1" />';
        echo '<div class="control-group"><div class="control-label"><label for="guest_count">Number of additional guests</label></div>';
        echo '<div class="controls"><select name="guest_count" id="guest_count" class="form-select" style="width:auto">';
        for ($i = 0; $i <= $guestCap; $i++) {
            echo '<option value="' . $i . '"' . ($i == $selected ? ' selected' : '') . '>' . $i . '</option>';
        }
        echo '</select><div class="form-text">This event allows up to ' . (int) $event->max_guests . ' guests per booking</div></div></div>';
        for ($i = 1; $i <= $guestCap; $i++) {
            $value = isset($existingGuests[$i - 1]) ? htmlspecialchars($existingGuests[$i - 1], ENT_QUOTES, 'UTF-8') : '';
            echo '<div class="control-group guest-name-field" data-guest-index="' . $i . '"' . ($i <= $selected ? '' : ' style="display:none"') . '>';
            echo '<div class="control-label"><label for="guest_name_' . $i . '">Guest ' . $i . ' name</label></div>';
            echo '<div class="controls"><input type="text" class="form-control" name="guests[]" id="guest_name_' . $i . '" maxlength="100" value="' . $value . '" /></div></div>';
        }
        // num_places and partner are set from the guests when saving
        echo '<input type="hidden" name="jform[num_places]" value="' . max(1, $selected + 1) . '" />';
        echo '<input type="hidden" name="jform[partner]" value="" />';
    } elseif ($existingPlaces > 1) {
        // An older booking for two people: keep its second person
        echo $this->form->renderField('num_places');
        echo $this->form->renderField('partner');
    } else {
        // Guests are off for this event: a single place
        echo '<input type="hidden" name="jform[num_places]" value="1" />';
        echo '<input type="hidden" name="jform[partner]" value="" />';
    }
    echo $this->form->renderField('special_request');
    echo $this->form->renderField('custom1');
    echo $this->form->renderField('custom2');

    // Payments are recorded in RA Treasurer: shown here, never changed by this form
    if (!empty($this->item->id)) {
        echo '<div class="control-group"><div class="control-label"><label>Amount paid</label></div>';
        echo '<div class="controls"><span class="form-control-plaintext">'
            . BookingHelper::money($this->item->amount_paid ?? null) . '</span>';
        echo '<div class="form-text">Recorded in RA Treasurer</div></div></div>';
    }
    echo '</fieldset>';
    echo '</div>';
    echo '</div>';
    echo HTMLHelper::_('uitab.endTab');
    echo HTMLHelper::_('uitab.addTab', 'myTab', 'event5', 'Publishing');
    echo '<div class="row-fluid">';
    echo '<div class="span10 form-horizontal">';
    echo '<fieldset class="adminform">';
    echo $this->form->renderField('state');
    echo $this->form->renderField('publication_date');
    echo $this->form->renderField('created');
    echo $this->form->renderField('creator');
    echo $this->form->renderField('confirmed');
    echo $this->form->renderField('confirmor');

    echo $this->form->renderField('cancelled');
    echo $this->form->renderField('cancellor');
    echo $this->form->renderField('id');
    echo '</fieldset>';
    echo '</div>';
    echo '</div>';
    echo HTMLHelper::_('uitab.endTab');
    ?>

</fieldset>
</div>
</div>


<input type="hidden" name="task" value=""/>
<?php echo HTMLHelper::_('form.token'); ?>

</form>
<script>
    // Show one name box per guest, as on the site booking form
    (function () {
        var select = document.getElementById('guest_count');
        if (!select) {
            return;
        }
        var fields = document.querySelectorAll('.guest-name-field');
        function update() {
            var count = parseInt(select.value, 10) || 0;
            fields.forEach(function (field) {
                var index = parseInt(field.getAttribute('data-guest-index'), 10);
                var input = field.querySelector('input');
                field.style.display = (index <= count) ? '' : 'none';
                input.required = (index <= count);
                if (index > count) {
                    input.value = '';
                }
            });
        }
        select.addEventListener('change', update);
        update();
    })();
</script>

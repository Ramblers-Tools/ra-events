<?php

/**
 * 19/02/25 CB set up $this->user from getCurrentUser
 * 05/03/25 CB support for bookings
 * 23/03/25 CB simplify message
 * 30/06/25 CB store $layout;
 * 26/07/25 CB save input parameters in user state
 * 07/04/26 CB showButton
 * 15/11/26 RH one ToolsHelper; "awaiting review" notice; $this->user in the edit check
 * 16/11/26 CB replaced bookingReports with booking_reports.showMenu
 * 18/12/26 RH Edit Event button also for the Event manager who created the event (EventsHelper::canEditEvent);
 *             $canEditEvent set again for the booking buttons (2.22.0 dropped it); Publish button for reviewers
 */

namespace Ramblers\Component\Ra_events\Site\View\Event;

// No direct access
defined('_JEXEC') or die;

use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use \Joomla\CMS\Factory;
use \Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Uri\Uri;
use \Joomla\CMS\User\CurrentUserInterface;
use Ramblers\Component\Ra_events\Site\Helpers\BookingHelper;
use Ramblers\Component\Ra_events\Site\Helpers\EventsHelper;
use Ramblers\Component\Ra_tools\Site\Helpers\ToolsHelper;

/**
 * View class for a list of Ra_events.
 *
 * @since  2.0.9
 */
class HtmlView extends BaseHtmlView implements CurrentUserInterface {

    protected $attachment_folder;
    protected $bookingHelper;
    protected $event_type_id;
    protected $event_type;
    protected $state;
    protected $item;
    protected $form;
    protected $layout;
    protected $menu_id;
    protected $params;
    protected $user;
    protected $toolsHelper;

    /**
     * Display the view
     *
     * @param   string  $tpl  Template name
     *
     * @return void
     *
     * @throws Exception
     */
    public function display($tpl = null) {
        $app = Factory::getApplication();
        $this->user = $this->getCurrentUser();
        $this->state = $this->get('State');
        $this->item = $this->get('Item');
//        var_dump($this->item);
        $this->params = $app->getParams('com_ra_events');
        $menu_params = $app->getMenu()->getActive()->getParams();
//        var_dump($menu_params);
        // menu id will have been passed as a parameter
        $this->menu_id = $app->input->getInt("Itemid");
        $this->layout = $app->input->getWord('layout');

// Save input parameters so we know to where return need to be
        $app->setUserState('com_ra_events.event.menu_id', $this->menu_id);
        $app->setUserState('com_ra_events.event.layout', $this->layout);
        $app->setUserState('com_ra_events.event.id', $this->item->id);
// Reset callback so after editing a booking, control passes back to here
        $app->setUserState('com_ra_events.event.callback', '');
        if (!empty($this->item)) {
            $this->form = $this->get('Form');
        }

        $this->attachment_folder = 'images/com_ra_events';
        // Find the type of event
        $this->event_type_id = $this->item->event_type_id;

        $this->toolsHelper = new ToolsHelper;
        $sql = 'SELECT description FROM #__ra_event_types WHERE id=' . (int) $this->event_type_id;
        $this->event_type = $this->toolsHelper->getValue($sql);

        // Only the organiser (or an editor) gets this far with an unpublished event
        if ($this->item->state == 0) {
            if ((new EventsHelper)->canPublishDirectly()) {
                $app->enqueueMessage('This event is awaiting review. Check it, then use Publish to put it on the site.', 'notice');
            } else {
                $app->enqueueMessage('This event is awaiting review by an administrator, so it is not yet visible to others.', 'notice');
            }
        }

        $this->bookingHelper = new BookingHelper;

        // Check for errors.
        if (count($errors = $this->get('Errors'))) {
            throw new \Exception(implode("\n", $errors));
        }


        if ($this->_layout == 'edit') {
            $authorised = $this->user->authorise('core.create', 'com_ra_events');

            if ($authorised !== true) {
                throw new \Exception(Text::_('JERROR_ALERTNOAUTHOR'));
            }
        }

        $this->redirectToOwnAddress();
        $this->_prepareDocument();
        parent::display($tpl);
    }

    /**
     * Prepares the document
     *
     * @return void
     *
     * @throws Exception
     */
    protected function _prepareDocument() {
        $app = Factory::getApplication();
        $menus = $app->getMenu();
        $title = null;

        // Because the application sets a default page title,
        // We need to get it from the menu item itself
        $menu = $menus->getActive();

        if ($menu) {
            $this->params->def('page_heading', $this->params->get('page_title', $menu->title));
        } else {
            $this->params->def('page_heading', Text::_('COM_RA_EVENTS_DEFAULT_PAGE_TITLE'));
        }

        $title = $this->params->get('page_title', '');

        if (empty($title)) {
            $title = $app->get('sitename');
        } elseif ($app->get('sitename_pagetitles', 0) == 1) {
            $title = Text::sprintf('JPAGETITLE', $app->get('sitename'), $title);
        } elseif ($app->get('sitename_pagetitles', 0) == 2) {
            $title = Text::sprintf('JPAGETITLE', $title, $app->get('sitename'));
        }

        $this->document->setTitle($title);

        if ($this->params->get('menu-meta_description')) {
            $this->document->setDescription($this->params->get('menu-meta_description'));
        }

        if ($this->params->get('menu-meta_keywords')) {
            $this->document->setMetadata('keywords', $this->params->get('menu-meta_keywords'));
        }

        if ($this->params->get('robots')) {
            $this->document->setMetadata('robots', $this->params->get('robots'));
        }

        // One address for search engines, whichever list or ?mode= the visitor came by
        $canonical = $this->canonicalAddress();
        if ($canonical !== '') {
            $this->document->addHeadLink(htmlspecialchars($canonical, ENT_QUOTES, 'UTF-8'), 'canonical');
        }
    }

    /**
     * The event's address under the menu item for its type (else the Diary, else the current one), with no query
     *
     * @return string  Full URL, or '' when there is no event
     */
    public function canonicalAddress(): string {
        if (empty($this->item->id)) {
            return '';
        }
        $itemId = (int) $this->menu_id;
        $layout = (string) $this->layout;
        $byType = 0;
        $diary = 0;
        $layouts = [];
        foreach (Factory::getApplication()->getMenu()->getItems('component', 'com_ra_events') as $m) {
            if (($m->query['view'] ?? '') !== 'events') {
                continue;
            }
            $layouts[(int) $m->id] = (string) ($m->query['layout'] ?? '');
            $type = (int) ($m->query['event_type_id'] ?? 0);
            if (!$byType && $type > 0 && $type === (int) $this->event_type_id) {
                $byType = (int) $m->id;
            }
            if (!$diary && ($m->query['layout'] ?? '') === 'all') {
                $diary = (int) $m->id;
            }
        }
        if ($byType || $diary) {
            $itemId = $byType ?: $diary;
            $layout = $layouts[$itemId];
        }
        // The list's layout (all, committee) is what matches the menu item when the address is built
        return Route::_('index.php?option=com_ra_events&view=event&Itemid=' . $itemId
            . ($layout !== '' ? '&layout=' . rawurlencode($layout) : '') . '&id=' . (int) $this->item->id,
            false, Route::TLS_IGNORE, true);
    }

    /**
     * Old addresses had only the number (/calendar/35.html): send them on to /calendar/35-title.html, keeping any query
     */
    private function redirectToOwnAddress(): void {
        $app = Factory::getApplication();
        if (empty($this->item->id) || !$app->get('sef') || $app->input->getMethod() !== 'GET'
            || $app->input->getCmd('format', 'html') !== 'html') {
            return;
        }
        $uri = Uri::getInstance();
        $have = preg_replace('/\.[a-z]+$/', '', basename($uri->getPath()));
        if ((int) $have !== (int) $this->item->id) {
            return;   // not an event address we built (e.g. index.php?option=...)
        }
        $want = Route::_('index.php?option=com_ra_events&view=event&Itemid=' . (int) $this->menu_id
            . ($this->layout ? '&layout=' . rawurlencode((string) $this->layout) : '') . '&id=' . (int) $this->item->id, false);
        if (preg_replace('/\.[a-z]+$/', '', basename(parse_url($want, PHP_URL_PATH))) === $have) {
            return;
        }
        $query = $uri->getQuery();
        $app->redirect($want . ($query !== '' ? (str_contains($want, '?') ? '&' : '?') . $query : ''), 301);
    }

    public function showButtons(){
    // returns a link to create/edit/send an email

        $back = 'index.php?option=com_ra_events&view=events' . '&Itemid=' . $this->menu_id;
        if ($this->layout == '') {
            $back .= '&event_type_id=' . $this->event_type_id;
        } else {
            $back .= '&layout=' . $this->layout;
        }
        $buttons = $this->toolsHelper->backButton(Route::_($back));

        // The event's own organiser, a user with core.edit, or the Event manager who created it
        $eventsHelper = new EventsHelper;
        $canEditEvent = $eventsHelper->canEditEvent($this->item);
        if ($canEditEvent) {
            $edit_event_target = 'index.php?option=com_ra_events&task=eventform.edit&id=' . $this->item->id;
            $edit_event_target .= '&Itemid=' . $this->menu_id;
            $buttons .= $this->toolsHelper->buildButton($edit_event_target, 'Edit Event', false, 'sunrise');
        }
        // Reviewers publish an event that is awaiting review
        if ((int) $this->item->state === 0 && $eventsHelper->canPublishDirectly()) {
            $buttons .= $this->toolsHelper->buildTaskButton('com_ra_events', 'event.publishEvent', 'Publish',
                    ['id' => (int) $this->item->id, 'Itemid' => (int) $this->menu_id], 'darkgreen');
        }

        // get any bookings, confirmed or provisional
 //       echo 'view: event id=' . $this->item->id . ' - event type id=' . $this->event_type_id . '<br>';
        $tot_bookings = $this->bookingHelper->countActiveBookings($this->item->id);

        // These all expose who's booked on (and let you message them), so - like
        // Edit Event - they're only for the event's own organiser or core.edit.
        if ($canEditEvent) {
            if ($tot_bookings > 1) {
                $target = 'index.php?option=com_ra_events&Itemid=' . $this->menu_id . '&';
                if ($this->item->emails_outstanding > 0) {
                    // A send is queued or in progress
                    $cancel_target = $target . 'task=event.cancelSending&id=' . $this->item->id;
                    $buttons .= $this->toolsHelper->buildButton($cancel_target, 'Cancel sending', false, 'red');
                } else {
                    $sql = 'SELECT id, processing_started, date_sent FROM `#__ra_mail_shots` ';
                    $sql .= 'WHERE event_id=' . (INT) $this->item->id;
                    $sql .= ' ORDER BY id DESC LIMIT 2';
//            echo $sql . '<br>';
                    $mailshot = $this->toolsHelper->getItem($sql);
                    if (is_null($mailshot) || !is_null($mailshot->processing_started)) {
                        // No mailshot yet, or the last one fully completed
                        $target .= 'view=mailshotform&event_id=' . $this->item->id;
                        $buttons .= $this->toolsHelper->buildButton($target, 'New message', false, 'darkgreen');
                    } else {
                        // Mailshot drafted but not yet queued
                        $edit_target = $target . 'view=mailshotform&id=' . $mailshot->id;
                        $edit_target .= '&event_id=' . $this->item->id;
                        $buttons .= $this->toolsHelper->buildButton($edit_target, 'Edit message', false, 'sunrise');

                        $send_target = $target . 'task=event.registerEmails&mailshot_id=' . $mailshot->id;
                        $send_target .= '&id=' . $this->item->id;
                        $buttons .= $this->toolsHelper->buildButton($send_target, 'Send message', false, 'red');
                    }
                }
            }
            if ($tot_bookings > 0) {
                $caption = 'Show Reports';
                $target = 'index.php?option=com_ra_events&Itemid=' . $this->menu_id;
                $target .= '&task=booking_reports.showMenu&id=' . $this->item->id;
                $buttons .= $this->toolsHelper->buildButton($target, $caption, False, 'darkgreen');
            }
        }
        return $buttons;
}

}

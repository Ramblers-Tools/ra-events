<?php

/*
 * Installation script
 * 16/09/23 CB Created from mailman script
 * 16/01/25 CB delete messages from update, seek /images/com_ra_events in JPATH_ROOT
 * N.B. delete getDatabaseVersion and getExtensionId
 * 09/0725 CB api_sites / sub_system
 * 22/07/25 CB emails/ref to INT
 * 31/07/25 CB this->version_required
 * 03/08/25 CB delete forms social.xml etc
 * 17/10/25 CB message if unable to delete file/folder
 * 02/11/25 CB dependent on Tools 3.4.4 (emails for event attendees)
 * 07/12/26 CB dependency checks (PHP, Joomla, com_ra_tools) and useful links moved to pkg_ra_events script
 * 11/12/26 CB Tools 4.5.3 needed (user picker for all groups); checked in the pkg_ra_events script
 * 11/12/26 CB on update, remove the front-end Select Users files (superseded by New Booking)
 * 17/12/26 RH card_payment_enabled and fee_per_place on ra_events (version 2.21.0)
 * 21/12/26 Claude quiet, as in com_ra_tools: versions and links are reported by the package script;
 *          database changes and deleted files reported one line each, failures as warnings;
 *          no upgrade steps if the installed version can't be read; JFactory replaced;
 *          unused helpers (buildButton, createTables, getVersions...) removed
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Filesystem\File;
use Joomla\Filesystem\Folder;

class Com_Ra_eventsInstallerScript {

    private $current_version;
    private $version_required;

    private function getDatabase(): DatabaseInterface {
        return Factory::getContainer()->get(DatabaseInterface::class);
    }

    private function message(string $message, string $type = 'message'): void {
        Factory::getApplication()->enqueueMessage($message, $type);
    }

    /**
     * $mode A: add the column, U: change it (keeping its name), D: drop it. Only a change made is
     * reported; a failure is a warning, so later steps still run.
     */
    function checkColumn($table, $column, $mode, $details = '') {
        $mode = strtoupper($mode);
        $db = $this->getDatabase();
        $exists = array_key_exists($column, $db->getTableColumns('#__' . $table, false));
        if (($mode == 'A' && $exists) || ($mode == 'D' && !$exists)) {
            return true;
        }
        if ($mode == 'U' && !$exists) {
            $this->message('Database: ' . $table . '.' . $column . ' not found, so not changed', 'warning');
            return false;
        }

        $sql = 'ALTER TABLE ' . $db->quoteName('#__' . $table) . ' ';
        if ($mode == 'A') {
            $sql .= 'ADD ' . $column . ' ' . $details;
            $done = 'added';
        } elseif ($mode == 'D') {
            $sql .= 'DROP ' . $column;
            $done = 'removed';
        } else {
            $sql .= 'CHANGE ' . $column . ' ' . $column . ' ' . $details;
            $done = 'changed';
        }
        try {
            $db->setQuery($sql)->execute();
        } catch (\Throwable $exception) {
            $this->message('Database: unable to alter ' . $table . '.' . $column . ': ' . $exception->getMessage(), 'warning');
            return false;
        }
        $this->message('Database: ' . $table . '.' . $column . ' ' . $done);

        return true;
    }

    /** Create a table if it doesn't exist; reported only if it is created */
    function checkTable($table, $details, $details2 = '') {
        $db = $this->getDatabase();
        $name = strtolower($db->replacePrefix('#__' . $table));
        if (in_array($name, array_map('strtolower', $db->getTableList()), true)) {
            return true;
        }
        try {
            $db->setQuery('CREATE TABLE ' . $db->quoteName('#__' . $table) . ' ' . $details)->execute();
            if ($details2 != '') {
                $db->setQuery('ALTER TABLE ' . $db->quoteName('#__' . $table) . ' ' . $details2)->execute();
            }
        } catch (\Throwable $exception) {
            $this->message('Database: unable to create ' . $table . ': ' . $exception->getMessage(), 'warning');
            return false;
        }
        $this->message('Database: ' . $table . ' created');

        return true;
    }

    /** Delete an obsolete file; reported only if it was there */
    private function deleteFile($target) {
        $path = JPATH_SITE . '/' . ltrim($target, '/');
        if (!is_file($path)) {
            return;
        }
        try {
            File::delete($path);
            $this->message($target . ' deleted');
        } catch (\Throwable $exception) {
            $this->message('Unable to delete ' . $target . ': ' . $exception->getMessage(), 'warning');
        }
    }

    /** Delete an obsolete folder; reported only if it was there */
    private function deleteFolder($target) {
        $path = JPATH_SITE . '/' . ltrim($target, '/');
        if (!is_dir($path)) {
            return;
        }
        try {
            Folder::delete($path);
            $this->message($target . ' deleted');
        } catch (\Throwable $exception) {
            $this->message('Unable to delete ' . $target . ': ' . $exception->getMessage(), 'warning');
        }
    }

    private function executeCommand($sql) {
        return $this->getDatabase()->setQuery($sql)->execute();
    }

    /** The version in com_ra_events' manifest cache, or null if it isn't recorded */
    public function getVersion($component = 'com_ra_events') {
        $db = $this->getDatabase();
        $type = 'component';
        $query = $db->getQuery(true)
                ->select($db->quoteName('manifest_cache'))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('type') . ' = :type')
                ->where($db->quoteName('element') . ' = :element')
                ->bind(':type', $type, ParameterType::STRING)
                ->bind(':element', $component, ParameterType::STRING);
        $data = json_decode((string) $db->setQuery($query)->loadResult());

        return (is_object($data) && isset($data->version)) ? (string) $data->version : null;
    }

    public function install($parent): bool {
        return true;
    }

    public function uninstall($parent): bool {
        return true;
    }

    public function update($parent): bool {
        return true;
    }

    public function postflight($type, $parent) {
        if ($type == 'uninstall') {
            return true;
        }

        // Select Users (the front-end list of profiles) was removed in 2.20.9, superseded
        // by New Booking. An update leaves old files in place, so remove them here.
        if ($type == 'update' && $this->current_version !== null && version_compare($this->current_version, '2.20.8', 'le')) {
            $this->deleteFile('/components/com_ra_events/src/Controller/ProfilesController.php');
            $this->deleteFile('/components/com_ra_events/src/Model/ProfilesModel.php');
            $this->deleteFolder('/components/com_ra_events/src/View/Profiles');
            $this->deleteFolder('/components/com_ra_events/tmpl/profiles');
            $this->deleteFile('/components/com_ra_events/forms/filter_profiles.xml');
        }

        // Links to Dashboard / Configure are displayed by the pkg_ra_events script
        return true;
    }

    public function preflight($type, $parent): bool {
        if ($type == 'uninstall') {
            return true;
        }
        // PHP, Joomla and com_ra_tools versions are checked by the pkg_ra_events script
        if ($type == 'install') {
            return true;
        }

        $this->current_version = $this->getVersion();
        if ($this->current_version === null) {
            // Without the previous version the upgrade steps below can't be chosen safely
            $this->message('The installed version of com_ra_events could not be read, so no database upgrade steps were run', 'warning');
            return true;
        }
        $this->version_required = '2.21.0';
        if (version_compare($this->current_version, $this->version_required, 'ge')) {
            return true;
        }
        if (version_compare($this->current_version, '2.20.9', 'le')) {
            // Optional card payment, taken by RA Treasurer through Stripe. RA Treasurer adds
            // these too (same definition); RA Events needs them for its event form
            $this->checkColumn('ra_events', 'card_payment_enabled', 'A', 'TINYINT NOT NULL DEFAULT 0; ');
            $this->checkColumn('ra_events', 'fee_per_place', 'A', 'DECIMAL(7,2) NULL DEFAULT NULL; ');
        }
        if (version_compare($this->current_version, '2.20.5', 'le')) {
            // Paid status reads amount_paid. RA Treasurer adds it too (same definition),
            // so this makes sure sites without RA Treasurer have it
            $this->checkColumn('ra_bookings', 'amount_paid', 'A', 'DECIMAL(7,2) NULL DEFAULT NULL; ');
        }
        if (version_compare($this->current_version, '2.20.4', 'le')) {
            // Member's agreement to us keeping their ICE details until they remove them
            $this->checkColumn('ra_ice_contacts', 'consent_date', 'A', 'DATETIME NULL DEFAULT NULL; ');
        }
        if (version_compare($this->current_version, '2.14.4', 'le')) {
            // No "AFTER <column>" here: these blocks run newest gate first, so a site
            // upgrading from before 2.12.0 reaches this one before max_guests exists and
            // the ALTER would fail, aborting the whole install. Column order is cosmetic.
            $this->checkColumn('ra_events', 'requires_ice', 'A', 'INT DEFAULT "0"; ');
            $sql = 'CREATE TABLE IF NOT EXISTS #__ra_ice_contacts (';
            $sql .= '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT, ';
            $sql .= '`user_id` INT NOT NULL, ';
            $sql .= '`contact_name` VARCHAR(100) NOT NULL, ';
            $sql .= '`relationship` VARCHAR(50) NOT NULL, ';
            $sql .= '`phone` VARCHAR(50) NOT NULL, ';
            $sql .= '`created` DATETIME NOT NULL, ';
            $sql .= '`modified` DATETIME NULL, ';
            $sql .= 'PRIMARY KEY (`id`), UNIQUE KEY idx_ice_user_id(user_id)';
            $sql .= ') DEFAULT COLLATE=utf8mb4_unicode_ci;';
            $this->executeCommand($sql);
        }
        if (version_compare($this->current_version, '2.11.0', 'le')) {
            // waiting_list_enabled is added by the 2.7.2 block below, which runs after
            // this one - so no "AFTER" clause (see the note on requires_ice above).
            $this->checkColumn('ra_events', 'multi_guest_enabled', 'A', 'INT DEFAULT "0"; ');
            $this->checkColumn('ra_events', 'max_guests', 'A', 'INT DEFAULT "1" AFTER multi_guest_enabled; ');
            $sql = 'CREATE TABLE IF NOT EXISTS #__ra_booking_guests (';
            $sql .= '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT, ';
            $sql .= '`booking_id` INT NOT NULL, ';
            $sql .= '`name` VARCHAR(100) NOT NULL, ';
            $sql .= '`created` DATETIME NOT NULL, ';
            $sql .= 'PRIMARY KEY (`id`), INDEX idx_booking_id(booking_id)';
            $sql .= ') DEFAULT COLLATE=utf8mb4_unicode_ci;';
            $this->executeCommand($sql);
        }
        if (version_compare($this->current_version, '2.10.6', 'le')) {
            $this->checkColumn('ra_event_types', 'description', 'U', 'VARCHAR(100) NOT NULL; ');
        }
        if (version_compare($this->current_version, '2.7.2', 'le')) {
            // max_bookings is added by the 2.1.2 block below, which runs after this one
            // - so no "AFTER" clause (see the note on requires_ice above).
            $this->checkColumn('ra_events', 'waiting_list_enabled', 'A', 'INT DEFAULT "0"; ');
            $sql = 'INSERT IGNORE INTO #__ra_event_states (seq,id,title) VALUES (4,-1,"Waitlisted")';
            $this->executeCommand($sql);
        }
        if (version_compare($this->current_version, '2.6.0', 'le')) {
            $this->checkColumn('ra_events', 'requires_payment', 'A', 'INT DEFAULT "0" AFTER bookable; ');
        }
        if (version_compare($this->current_version, '2.5.1', 'le')) {
            $this->checkColumn('ra_bookings', 'is_paid', 'A', 'TINYINT(1) NOT NULL DEFAULT "0" AFTER cancelled_by; ');
            $this->checkColumn('ra_bookings', 'paid_date', 'A', 'DATETIME NULL AFTER is_paid; ');
            $this->checkColumn('ra_bookings', 'paid_by', 'A', 'INT NOT NULL DEFAULT "0" AFTER paid_date; ');
        }
        if (version_compare($this->current_version, '2.5.0', 'le')) {
            $this->checkColumn('ra_events', 'emails_outstanding', 'A', 'INT DEFAULT "0" AFTER attachment_description; ');
            $this->checkColumn('ra_events', 'booking1_hint', 'U', 'VARCHAR(100) NULL; ');
            $this->checkColumn('ra_events', 'booking2_hint', 'U', 'VARCHAR(100) NULL; ');
            $this->checkColumn('ra_logfile', 'sub_system', 'U', 'VARCHAR(12) NULL; ');
//           $sql = 'DROP TABLE `#__ra_event_type ';
//            $this->executeCommand($sql);
        }
        if (version_compare($this->current_version, '2.4.4', 'le')) {
            $this->checkColumn('ra_emails', 'ref', 'u', 'INT NULL DEFAULT "0";');
        }
        if (version_compare($this->current_version, '2.4.0', 'le')) {
            $this->checkColumn('ra_bookings', 'special_request', 'A', 'varchar(100) NULL AFTER partner ; ');
            $this->checkColumn('ra_emails', 'ref', 'u', 'INT NULL DEFAULT "0";');
            /*
              INSERT INTO `j4_ra_event_states` (`id`, `seq`, `title`) VALUES ('-2', '3', 'Cancelled');
              INSERT INTO `j4_ra_event_states` (`id`, `seq`, `title`) VALUES ('0', '1', 'Provisional');
              INSERT INTO `j4_ra_event_states` (`id`, `seq`, `title`) VALUES ('1', '2', 'Confirmed');

              INSERT INTO `i1oj4_ra_event_states` (`id`, `seq`, `title`) VALUES ('-2', '3', 'Cancelled');
              INSERT INTO `i1oj4_ra_event_states` (`id`, `seq`, `title`) VALUES ('0', '1', 'Provisional');
              INSERT INTO `i1oj4_ra_event_states` (`id`, `seq`, `title`) VALUES ('1', '2', 'Confirmed');
             */
        }

        if (version_compare($this->current_version, $this->version_required, 'ge')) {
            $this->deleteFolder('/components/com_ra_events/src/View/Myevents');
            $this->deleteFolder('components/com_ra_events/src/View/Myevents');
            $this->deleteFile('components/administrator/com_ra_events/forms/committee.xml');
            $this->deleteFile('components/administrator/com_ra_events/forms/new.xml');
            $this->deleteFile('components/administrator/com_ra_events/forms/social.xml');
            $this->deleteFile('components/administrator/com_ra_events/forms/training.xml');
        }
        if (version_compare($this->current_version, '2.5.0', 'le')) {
            $this->checkColumn('ra_events', 'booking1', 'A', 'varchar(50) NULL AFTER booking_info ; ');
            $this->checkColumn('ra_events', 'booking1_hint', 'A', 'varchar(50) NULL AFTER booking1 ; ');
            $this->checkColumn('ra_events', 'booking2', 'A', 'varchar(50) NULL AFTER booking1_hint ; ');
            $this->checkColumn('ra_events', 'booking2_hint', 'A', 'varchar(50) NULL AFTER booking2 ; ');

            $this->checkColumn('ra_bookings', 'custom1', 'A', 'varchar(50) NOT NULL DEFAULT "?" AFTER partner ; ');
            $this->checkColumn('ra_bookings', 'custom2', 'A', 'varchar(50) NOT NULL DEFAULT "?" AFTER custom1 ; ');

            $sql = 'UPDATE #__ra_bookings SET custom1 = "?" , custom2="?"';
            $this->executeCommand($sql);
            $sql = 'UPDATE `#__ra_events` Set api_site_id = NULL where api_site_id = 0';
            $this->executeCommand($sql);
        }
        // $sql = 'UPDATE `#__ra_events` Set api_site_id = NULL where api_site_id = 0';
        if (version_compare($this->current_version, '2.1.7', 'le')) {
            $this->checkColumn('ra_emails', 'ref', 'U', 'INT DEFAULT "0"; ');
            $this->deleteFolder('/components/com_ra_events/scr/View/Myevents');
            $this->deleteFolder('/components/com_ra_events/tmpl/myevents');
        }
        if (version_compare($this->current_version, '2.1.6', 'le')) {
            $this->checkColumn('ra_api_sites', 'sub_system', 'A', 'VARCHAR(10) NOT NULL AFTER id; ');

            $this->deleteFile('/components/com_ra_events/src/tmpl/bookingform/default.xml');
            $this->deleteFolder('/components/com_ra_events/tmpl/bookings');
            $this->deleteFolder('/components/com_ra_events/tmpl/profile/');

            $this->deleteFile('/components/com_ra_events/src/Controller/MybookingsController');
            $this->deleteFile('/components/com_ra_events/src/Model/MybookingsModel');
            $this->deleteFolder('/components/com_ra_events/scr/View/Mybookings');
            $this->deleteFolder('/components/com_ra_events/tmpl/mybookings/');
            // 20/07/25
            $this->deleteFile('/components/com_ra_events/src/Controller/BookingformController');
            $this->deleteFile('/components/com_ra_events/src/Model/BookingformModel');
            $this->deleteFolder('/components/com_ra_events/scr/View/Bookingform');
            $this->deleteFolder('/components/com_ra_events/tmpl/bookingform/');
            // ALTER TABLE `dev_ra_events` ADD INDEX `idx_api_site_id` (`api_site_id`);
        }
        if (version_compare($this->current_version, '2.1.2', 'le')) {
            $this->checkColumn('ra_events', 'max_bookings', 'A', 'INT DEFAULT "20" AFTER bookable; ');
            $this->checkColumn('ra_events', 'api_site_id', 'A', 'INT NULL AFTER booking_info; ');
            $this->checkColumn('ra_events', 'original_id', 'A', 'INT NULL AFTER api_site_id; ');
            $this->checkColumn('ra_events', 'num_bookings', 'A', 'INT DEFAULT "0" AFTER original_id; ');
//      $this->checkIndex('ra_events', 'api_site_id');
            $details = '`id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT,
                `sub_system` VARCHAR(10) NOT NULL ,
                `url` VARCHAR(100) NOT NULL ,
                `token` VARCHAR(255) NOT NULL ,
                `colour` VARCHAR(22) NOT NULL ,
                `state` TINYINT(1) NULL  DEFAULT 1,
                `ordering` INT NULL DEFAULT 0,
                `checked_out` INT(11) UNSIGNED,
                `checked_out_time` DATETIME NULL DEFAULT NULL ,
                `created` DATETIME NULL DEFAULT NULL ,
                `created_by` INT(11)  NULL DEFAULT 0,
                `modified` DATETIME NULL  DEFAULT NULL ,
                `modified_by` INT(11) NULL  DEFAULT 0,
                PRIMARY KEY (`id`)
                ) DEFAULT COLLATE=utf8mb4_unicode_ci; ';
            $this->checkTable('ra_api_sites', $details);
        }
//        if (version_compare($this->current_version, '4.5.0', 'le')) {
//            $this->checkColumn('ra_events', 'booking1_hint', 'U', 'VARCHAR(100); ');
//            $this->checkColumn('ra_events', 'booking2_hint', 'U', 'VARCHAR(100); ');
//        }
        return true;
    }

}

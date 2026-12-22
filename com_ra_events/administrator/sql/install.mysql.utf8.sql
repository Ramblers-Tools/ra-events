# 05/03/25 CB 7 new fields to ra_events + ra_bookings + ra_event_states
# 06/03/25 CB change ra_event_type to ra_event_types
# 29/03/25 CB max_bookings
# 15/06/25 CB api_sites
# 19/06/25 CB additional fields in ra_events and api_sites
# 29/06/25 CB add indices to ra_events
# 07/07/25 CB removed api_sites
# 10/09/25 CB delete event_time_end
# 02/10/25 CB 2.5.0: extra fields to cutomise bookings
# 12/02/26 CB delete events/cat_id
# 30/03/26 CB ra_recipients and ra_mailshots
# 17/06/25 CB increase length of booking hints 50 -> 100
# 21/08/26 RH add is_paid/paid_date/paid_by to ra_bookings
# 21/08/26 RH add requires_payment to ra_events
# 22/08/26 RH add waiting_list_enabled to ra_events, Waitlisted event state
# 26/08/26 RH add multi_guest_enabled/max_guests to ra_events, ra_booking_guests
# 05/10/26 RH add requires_ice to ra_events, ra_ice_contacts
# 09/12/26 RH ra_bookings.amount_paid (also added by RA Treasurer), read for paid status
# 09/12/26 RH ra_ice_contacts.consent_date: when the member agreed to us keeping their details
# 16/11/27 CB added expiry_date to ice_contacts
# 17/12/26 RH card_payment_enabled/fee_per_place on ra_events (card payment through RA Treasurer)
# 21/12/26 RH ra_events details/reports/minutes TEXT -> MEDIUMTEXT (AGM reports went over 64 KB)
#-------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `#__ra_bookings` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `event_id` INT NOT NULL,
    `user_id` INT NOT NULL,
    `num_places` INT NOT NULL DEFAULT "1",
    `partner` VARCHAR(50) NULL ,
    `special_request` VARCHAR(100) NULL ,
    `custom1` varchar(50) NOT NULL DEFAULT "?" ,
    `custom2` varchar(50) NOT NULL DEFAULT "?" ,
    `state` INT DEFAULT 0,
    `created` DATETIME NOT NULL,
    `created_by` INT NOT NULL,
    `confirmed` DATETIME NULL,
    `confirmed_by` INT NOT NULL DEFAULT 0,
    `cancelled` DATETIME NULL,
    `cancelled_by` INT NOT NULL DEFAULT 0,
    `is_paid` TINYINT(1) NOT NULL DEFAULT 0,
    `paid_date` DATETIME NULL,
    `paid_by` INT NOT NULL DEFAULT 0,
    `amount_paid` DECIMAL(7,2) NULL DEFAULT NULL,
PRIMARY KEY (`id`),
INDEX idx_event_id(event_id),
INDEX idx_userid(user_id)
) DEFAULT COLLATE=utf8mb4_unicode_ci;

#-------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `#__ra_booking_guests` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `booking_id` INT NOT NULL,
    `name` VARCHAR(100) NOT NULL,
    `created` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    INDEX idx_booking_id(booking_id)
) DEFAULT COLLATE=utf8mb4_unicode_ci;

#-------------------------------------------------------------------------------
# In Case of Emergency contact details, one row per member (user_id is the Joomla user id)
CREATE TABLE IF NOT EXISTS `#__ra_ice_contacts` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT UNSIGNED NOT NULL ,
    `contact_name` VARCHAR(100)  NOT NULL ,
    `relationship` VARCHAR(50)  NOT NULL ,
    `phone` VARCHAR(50)  NOT NULL ,
    `created` DATETIME NULL  DEFAULT NULL ,
    `created_by` INT(11)  NULL  DEFAULT 0,
    `modified` DATETIME NULL DEFAULT NULL ,
    `modified_by` INT(11)  NULL DEFAULT 0,
    `expiry_date` DATETIME NULL DEFAULT NULL ,
    `consent_date` DATETIME NULL DEFAULT NULL ,
    PRIMARY KEY (`id`),
    UNIQUE KEY idx_ice_user_id(user_id)
) DEFAULT COLLATE=utf8mb4_unicode_ci;

#-------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `#__ra_events` (
    `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT,
    `event_id` INT NULL ,
    `event_date` DATE NULL ,
    `event_date_end` DATE NULL ,
    `event_time` VARCHAR(5) NOT NULL DEFAULT "19:00",
    `event_type_id` INT  NOT NULL,
    `title` VARCHAR(255)  NULL DEFAULT "",
    `details` MEDIUMTEXT DEFAULT NULL,
    `reports` MEDIUMTEXT DEFAULT NULL,
    `minutes` MEDIUMTEXT DEFAULT NULL,
    `group_code` varchar(4) NOT NULL,
    `location` text NULL,
    `contact_id` int(11) DEFAULT "0",
    `url` VARCHAR(255)  NULL  DEFAULT "",
    `url_description` VARCHAR(255)  NULL  DEFAULT "",
    `attachments` VARCHAR(255)  NULL  DEFAULT "",
    `attachment_description` VARCHAR(255)  NULL  DEFAULT "",
    `emails_outstanding` INT DEFAULT "0",
    `publication_date`DATETIME NULL , 
    `shareable` INT DEFAULT '0',
    `share_date` DATETIME NULL DEFAULT NULL,
    `bookable`INT DEFAULT '0',
    `requires_payment` INT DEFAULT '0',
    `card_payment_enabled` TINYINT NOT NULL DEFAULT 0,
    `fee_per_place` DECIMAL(7,2) NULL DEFAULT NULL,
    `max_bookings`INT DEFAULT '20',
    `waiting_list_enabled` INT DEFAULT '0',
    `multi_guest_enabled` INT DEFAULT '0',
    `max_guests` INT DEFAULT '1',
    `requires_ice` INT DEFAULT '0',
    `num_bookings`INT DEFAULT '0',
    `notify_organiser`INT DEFAULT '0',
    `booking_info` TEXT DEFAULT NULL,
    `booking1` varchar(50) NULL,
    `booking1_hint` varchar(50) NULL ,
    `booking2` varchar(100) NULL ,
    `booking2_hint` varchar(100) NULL,
    `api_site_id` INT NULL,  
    `original_id` INT NULL,  
    `created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,   
    `created_by` INT NULL DEFAULT "0",
    `modified` DATETIME NULL DEFAULT NULL,
    `modified_by` INT NULL DEFAULT "0",
    `checked_out_time` DATETIME NULL  DEFAULT NULL ,
    `checked_out` INT NULL,  
    `state` TINYINT(1)  NULL  DEFAULT 1,

    PRIMARY KEY (`id`),
    INDEX idx_event_type_id(event_type_id),
    INDEX idx_api_site_id(api_site_id),
    INDEX idx_original_id(original_id)
) DEFAULT COLLATE=utf8mb4_unicode_ci;

#-------------------------------------------------------------------------------
DROP TABLE IF EXISTS `#__ra_event_states`;
CREATE TABLE `#__ra_event_states` (
    id INT NOT NULL,
    seq INT NOT NULL,
    title VARCHAR(11),
PRIMARY KEY (`id`)
) DEFAULT COLLATE=utf8mb4_unicode_ci;

INSERT INTO `#__ra_event_states` (seq,id,title) VALUES
(1,0,'Provisional'),
(2,1,'Confirmed'),
(3,-2, 'Cancelled'),
(4,-1, 'Waitlisted');
#-------------------------------------------------------------------------------
DROP TABLE IF EXISTS `#__ra_event_types`;
CREATE TABLE IF NOT EXISTS `#__ra_event_types` (
    `id` int(11) UNSIGNED  NOT NULL AUTO_INCREMENT,
    `description` varchar(100) NOT NULL,
    `ordering` INT NOT NULL DEFAULT 0,
    `state` TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB COLLATE=utf8mb4_unicode_ci;

INSERT INTO `#__ra_event_types` (`description`,`ordering`) VALUES
    ('Committee meeting',10),
    ('Social event',20),
    ('Training',30),
    ('Holiday/weekend',40);
#-------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `#__ra_mail_recipients` (
	`id` INT NOT NULL AUTO_INCREMENT,
	`mailshot_id` INT NOT NULL,
	`user_id` INT NOT NULL,
	`email` VARCHAR(100) NOT NULL,
	`created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `created_by` INT NULL DEFAULT "0",
	`ip_address` VARCHAR(50) NOT NULL,
    PRIMARY KEY (`id`),
    INDEX idx_user_id(user_id),
    INDEX idx_mailshot_id(mailshot_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;
# ------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `#__ra_mail_shots` (
	`id` INT NOT NULL AUTO_INCREMENT,
	`record_type` VARCHAR(1) DEFAULT "M" NOT NULL,
        `mail_list_id` INT NULL,
        `event_id` INT NULL,
        `title` VARCHAR(255) NOT NULL,
        `body` longtext NOT NULL,
        `final_message` longtext,
        `attachment` VARCHAR(255) NOT NULL DEFAULT '',
        `processing_started` DATETIME DEFAULT NULL,
        `date_sent` DATETIME DEFAULT NULL,
        `state` TINYINT NOT NULL,
 	`created` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,   
	`created_by` INT NULL DEFAULT "0",
 	`modified` DATETIME NULL DEFAULT NULL,
	`modified_by`INT NULL DEFAULT "0",
    PRIMARY KEY (`id`),
    INDEX idx_mail_list_id(mail_list_id),
    INDEX idx_event_id(event_id),
    INDEX idx_created_by(created_by)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;
# ------------------------------------------------------------------------------

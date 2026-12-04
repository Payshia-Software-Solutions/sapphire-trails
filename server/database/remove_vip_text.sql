-- Remove the word "VIP" from CMS-managed website content.
-- Safe to run more than once. Issued invoices (invoices.notes) are left unchanged on purpose.
UPDATE `site_content` SET `content` = REPLACE(`content`, 'VIP ', '') WHERE CAST(`content` AS BINARY) LIKE '%VIP %';
UPDATE `articles` SET `description` = REPLACE(`description`, 'VIP ', '') WHERE CAST(`description` AS BINARY) LIKE '%VIP %';
UPDATE `articles` SET `content_html` = REPLACE(`content_html`, 'VIP ', '') WHERE CAST(`content_html` AS BINARY) LIKE '%VIP %';
UPDATE `articles` SET `title` = REPLACE(`title`, 'VIP ', '') WHERE CAST(`title` AS BINARY) LIKE '%VIP %';
UPDATE `tour_packages` SET `tour_page_description` = REPLACE(`tour_page_description`, 'VIP ', ''), `meta_description` = REPLACE(`meta_description`, 'VIP ', ''), `tour_page_title` = REPLACE(`tour_page_title`, 'VIP ', ''), `homepage_title` = REPLACE(`homepage_title`, 'VIP ', ''), `homepage_description` = REPLACE(`homepage_description`, 'VIP ', '');
UPDATE `tour_highlights` SET `title` = REPLACE(`title`, 'VIP ', ''), `description` = REPLACE(`description`, 'VIP ', '');
UPDATE `tour_itinerary` SET `title` = REPLACE(`title`, 'VIP ', ''), `description` = REPLACE(`description`, 'VIP ', '');
UPDATE `tour_inclusions` SET `title` = REPLACE(`title`, 'VIP ', ''), `description` = REPLACE(`description`, 'VIP ', '');

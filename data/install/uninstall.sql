SET foreign_key_checks = 0;
DROP TABLE IF EXISTS `search_suggestion_site`;
DROP TABLE IF EXISTS `search_suggestion`;
DROP TABLE IF EXISTS `search_suggester`;
DROP TABLE IF EXISTS `search_config`;
DROP TABLE IF EXISTS `search_engine`;
DELETE FROM `setting` WHERE `id` = 'advancedsearch_values_cache_reset';

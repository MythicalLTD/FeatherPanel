-- Custom startup command of a WebSpace, NULL uses the one of its WebPlate. Safe to re-run.
ALTER TABLE `featherpanel_webspaces`
	ADD COLUMN IF NOT EXISTS `startup` TEXT NULL DEFAULT NULL AFTER `image`;

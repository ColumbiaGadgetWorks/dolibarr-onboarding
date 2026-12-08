-- Approvals asked on Discord: one row per person asked, with the private thread
-- and message the website Worker posted. A button press comes back with the
-- token, and only the Discord user stored here may use it.
CREATE TABLE llx_onboarding_discord(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer DEFAULT 1 NOT NULL,
	kind varchar(16) NOT NULL,
	fk_object integer NOT NULL,
	email varchar(255) NOT NULL,
	discord_user varchar(32),
	token varchar(64) NOT NULL,
	status varchar(16) DEFAULT 'open' NOT NULL,
	thread_id varchar(32),
	message_id varchar(32),
	result varchar(255),
	datec datetime,
	date_done datetime
) ENGINE=innodb;

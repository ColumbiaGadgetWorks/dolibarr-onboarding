-- Access requests: one row per member asking for one service. needs and
-- approvals are JSON, as on purchase requests. status: pending, approved,
-- granted, rejected, cancelled or failed.
CREATE TABLE llx_onboarding_access_request(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer DEFAULT 1 NOT NULL,
	ref varchar(32),
	fk_adherent integer NOT NULL,
	fk_service integer NOT NULL,
	reason text,
	status varchar(16) DEFAULT 'pending' NOT NULL,
	needs varchar(255),
	approvals text,
	token varchar(64),
	ip varchar(64),
	decided_by varchar(255),
	datec datetime,
	date_decided datetime,
	date_done datetime
) ENGINE=innodb;

-- Access requests: what a member holds, one row per member, service and target
-- (target is "type:name", e.g. authentik:cgw-member). status: active, warned,
-- paused, revoked or error. pause_reason: lapse, admin or training.
-- external_id is the id the outside system knows them by (authentik pk, GitHub login).
CREATE TABLE llx_onboarding_access_grant(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer DEFAULT 1 NOT NULL,
	fk_adherent integer NOT NULL,
	fk_service integer NOT NULL,
	fk_request integer,
	target varchar(191) NOT NULL,
	status varchar(16) DEFAULT 'active' NOT NULL,
	pause_reason varchar(16),
	external_id varchar(255),
	warned_at datetime,
	paused_at datetime,
	last_check datetime,
	attempts integer DEFAULT 0 NOT NULL,
	last_error varchar(255),
	datec datetime,
	date_modif datetime
) ENGINE=innodb;

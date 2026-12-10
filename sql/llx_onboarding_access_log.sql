-- Access requests: every step, append-only (rows are never changed or deleted).
-- action: request, approve, reject, grant, warn, pause, resume, revoke, drift,
-- error, or service (a catalogue change). actor: a Dolibarr login, an email,
-- discord:<id> or cron.
CREATE TABLE llx_onboarding_access_log(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer DEFAULT 1 NOT NULL,
	fk_grant integer,
	fk_request integer,
	fk_adherent integer,
	fk_service integer,
	action varchar(16) NOT NULL,
	actor varchar(255),
	detail text,
	datec datetime
) ENGINE=innodb;

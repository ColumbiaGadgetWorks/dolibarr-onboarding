-- An email code sent to set up a browser for the member tab. ticket_hash is the
-- SHA-256 of the ticket the browser holds while the person reads their email;
-- code_hash the SHA-256 of the ticket and the six digits together.
CREATE TABLE llx_onboarding_tab_code(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer DEFAULT 1 NOT NULL,
	fk_adherent integer NOT NULL,
	ticket_hash varchar(64) NOT NULL,
	code_hash varchar(64) NOT NULL,
	attempts integer DEFAULT 0 NOT NULL,
	used integer DEFAULT 0 NOT NULL,
	ip varchar(64),
	datec datetime
) ENGINE=innodb;

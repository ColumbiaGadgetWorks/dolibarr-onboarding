-- Access requests: the catalogue of services a member can be given (an
-- authentik group, a GitHub team...). targets and requires are JSON lists;
-- approver_roles are role tags, comma separated. A protected service is never
-- taken away by the nightly check.
CREATE TABLE llx_onboarding_access_service(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer DEFAULT 1 NOT NULL,
	ref varchar(32) NOT NULL,
	label varchar(128) NOT NULL,
	description text,
	mode varchar(16) DEFAULT 'request' NOT NULL,
	targets text,
	approver_roles varchar(255),
	approvals_needed integer DEFAULT 1 NOT NULL,
	requires text,
	protected integer DEFAULT 0 NOT NULL,
	active integer DEFAULT 1 NOT NULL,
	fk_user_creat integer,
	fk_user_modif integer,
	datec datetime,
	date_modif datetime
) ENGINE=innodb;

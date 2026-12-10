-- The bank entries written for each Givebutter transaction (the payment and
-- Givebutter's fee, and a refund) on the Givebutter bank account, so each is written once
-- however often the webhook, the hourly sync or a catch-up sees it.
CREATE TABLE llx_onboarding_gb_bank(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer DEFAULT 1 NOT NULL,
	gb_transaction_id varchar(64) NOT NULL,
	kind varchar(20) NOT NULL,
	amount double(24,8) DEFAULT 0,
	fee double(24,8) DEFAULT 0,
	transacted_at datetime,
	fk_bank integer,
	fk_bank_fee integer,
	fk_bank_refund integer,
	refunded_at datetime,
	note varchar(255),
	datec datetime,
	tms timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;

-- The member tab: prepaid credit spent on sodas, water and materials by tapping
-- an NFC tag. Append-only: a member's balance is the sum of their rows.
--   kind: welcome (starting credit), topup (a Givebutter payment), buy (a tap),
--         undo (takes back a buy, fk_undo), adjust (correction by staff)
--   fk_adherent 0: a top-up that matched no member yet (email says who paid)
--   nonce: makes a repeated request count once (the buy page's id, welcome:<member>, undo:<row>)
CREATE TABLE llx_onboarding_tab(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer DEFAULT 1 NOT NULL,
	fk_adherent integer DEFAULT 0 NOT NULL,
	amount double(24,8) NOT NULL,
	kind varchar(12) NOT NULL,
	fk_product integer,
	qty double(24,8),
	label varchar(255),
	nonce varchar(80),
	fk_undo integer,
	gb_transaction_id varchar(64),
	email varchar(255),
	fk_device integer,
	fk_user integer,
	note varchar(255),
	datec datetime
) ENGINE=innodb;

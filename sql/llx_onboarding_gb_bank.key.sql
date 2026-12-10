ALTER TABLE llx_onboarding_gb_bank ADD UNIQUE INDEX uk_onboarding_gb_bank_tx (gb_transaction_id, entity);
ALTER TABLE llx_onboarding_gb_bank ADD INDEX idx_onboarding_gb_bank_bank (fk_bank);
ALTER TABLE llx_onboarding_gb_bank ADD INDEX idx_onboarding_gb_bank_fee (fk_bank_fee);

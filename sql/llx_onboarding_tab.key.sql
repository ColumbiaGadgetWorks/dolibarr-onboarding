ALTER TABLE llx_onboarding_tab ADD INDEX idx_onboarding_tab_member (entity, fk_adherent);
ALTER TABLE llx_onboarding_tab ADD UNIQUE INDEX uk_onboarding_tab_nonce (nonce, entity);
ALTER TABLE llx_onboarding_tab ADD UNIQUE INDEX uk_onboarding_tab_tx (gb_transaction_id, entity);

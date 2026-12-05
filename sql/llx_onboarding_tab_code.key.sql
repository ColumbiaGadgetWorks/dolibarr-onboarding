ALTER TABLE llx_onboarding_tab_code ADD UNIQUE INDEX uk_onboarding_tab_code_ticket (ticket_hash);
ALTER TABLE llx_onboarding_tab_code ADD INDEX idx_onboarding_tab_code_member (fk_adherent, datec);

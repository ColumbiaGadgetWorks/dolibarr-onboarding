ALTER TABLE llx_onboarding_tab_device ADD UNIQUE INDEX uk_onboarding_tab_device_token (token_hash);
ALTER TABLE llx_onboarding_tab_device ADD INDEX idx_onboarding_tab_device_member (fk_adherent);

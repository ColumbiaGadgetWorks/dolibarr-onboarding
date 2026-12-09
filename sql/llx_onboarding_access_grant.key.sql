ALTER TABLE llx_onboarding_access_grant ADD UNIQUE INDEX uk_onboarding_access_grant(fk_adherent, fk_service, target);
ALTER TABLE llx_onboarding_access_grant ADD INDEX idx_onboarding_access_grant_service(fk_service, status);

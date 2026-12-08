ALTER TABLE llx_onboarding_discord ADD UNIQUE INDEX uk_onboarding_discord_token(token);
ALTER TABLE llx_onboarding_discord ADD INDEX idx_onboarding_discord_object(kind, fk_object);

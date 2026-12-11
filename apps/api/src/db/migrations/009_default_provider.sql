-- Default mail provider: new domains go here when their MX does not already point at a configured provider.
-- Customers never pick a provider; the platform owner sets one default per organization.
ALTER TABLE providers ADD COLUMN IF NOT EXISTS is_default boolean NOT NULL DEFAULT false;
CREATE UNIQUE INDEX IF NOT EXISTS providers_one_default ON providers (org_id) WHERE is_default;
-- Existing installations: the oldest enabled provider becomes the default, so nothing changes for a single-provider setup.
UPDATE providers p SET is_default = true
WHERE p.id IN (SELECT DISTINCT ON (org_id) id FROM providers WHERE enabled ORDER BY org_id, created_at)
  AND NOT EXISTS (SELECT 1 FROM providers x WHERE x.org_id = p.org_id AND x.is_default);

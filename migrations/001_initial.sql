CREATE TABLE users (
  id INTEGER PRIMARY KEY,
  username TEXT NOT NULL UNIQUE COLLATE NOCASE,
  password_hash TEXT NOT NULL,
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now'))
);
CREATE TABLE sessions (
  token_hash TEXT PRIMARY KEY,
  user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  csrf TEXT NOT NULL,
  expires_at INTEGER NOT NULL
);
CREATE INDEX sessions_expiry ON sessions(expires_at);
CREATE TABLE login_attempts (
  id INTEGER PRIMARY KEY,
  ip TEXT NOT NULL,
  username TEXT NOT NULL,
  attempted_at INTEGER NOT NULL
);
CREATE INDEX attempts_time ON login_attempts(attempted_at);
CREATE TABLE brand (
  id INTEGER PRIMARY KEY CHECK(id = 1),
  name TEXT NOT NULL DEFAULT 'iMarketing',
  tagline TEXT NOT NULL DEFAULT 'Good strategy. Real momentum.',
  description TEXT NOT NULL DEFAULT 'A clear direction for every month. Explore our marketing priorities, campaigns, and the progress behind them.',
  logo TEXT NOT NULL DEFAULT '',
  primary_color TEXT NOT NULL DEFAULT '#5b6b48',
  accent_color TEXT NOT NULL DEFAULT '#e9b86a',
  revision INTEGER NOT NULL DEFAULT 1
);
INSERT INTO brand(id) VALUES(1);
CREATE TABLE plans (
  id INTEGER PRIMARY KEY,
  month INTEGER NOT NULL CHECK(month BETWEEN 1 AND 12),
  year INTEGER NOT NULL CHECK(year BETWEEN 2000 AND 2100),
  title TEXT NOT NULL,
  theme TEXT NOT NULL,
  objective TEXT NOT NULL,
  currency TEXT NOT NULL,
  total_budget_cents INTEGER NOT NULL CHECK(total_budget_cents >= 0),
  status TEXT NOT NULL DEFAULT 'draft' CHECK(status IN ('draft','published')),
  revision INTEGER NOT NULL DEFAULT 1,
  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
  updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
  UNIQUE(year, month)
);
CREATE TABLE goals (
  id INTEGER PRIMARY KEY,
  plan_id INTEGER NOT NULL REFERENCES plans(id) ON DELETE CASCADE,
  metric_name TEXT NOT NULL,
  baseline REAL NOT NULL,
  target REAL NOT NULL,
  actual REAL NOT NULL,
  measurement_source TEXT NOT NULL
);
CREATE TABLE audiences (
  id INTEGER PRIMARY KEY,
  plan_id INTEGER NOT NULL REFERENCES plans(id) ON DELETE CASCADE,
  segment TEXT NOT NULL,
  needs TEXT NOT NULL,
  value_proposition TEXT NOT NULL,
  offer TEXT NOT NULL,
  key_message TEXT NOT NULL
);
CREATE TABLE campaigns (
  id INTEGER PRIMARY KEY,
  plan_id INTEGER NOT NULL REFERENCES plans(id) ON DELETE CASCADE,
  name TEXT NOT NULL,
  objective TEXT NOT NULL,
  audience TEXT NOT NULL,
  channels TEXT NOT NULL,
  deliverables TEXT NOT NULL,
  owner TEXT NOT NULL,
  start_date TEXT NOT NULL,
  end_date TEXT NOT NULL,
  status TEXT NOT NULL CHECK(status IN ('planned','active','completed','paused')),
  budget_cents INTEGER NOT NULL CHECK(budget_cents >= 0),
  success_metrics TEXT NOT NULL
);
CREATE TABLE activities (
  id INTEGER PRIMARY KEY,
  plan_id INTEGER NOT NULL REFERENCES plans(id) ON DELETE CASCADE,
  title TEXT NOT NULL,
  date TEXT NOT NULL,
  campaign_id INTEGER REFERENCES campaigns(id) ON DELETE SET NULL,
  channel TEXT NOT NULL,
  owner TEXT NOT NULL,
  description TEXT NOT NULL,
  status TEXT NOT NULL CHECK(status IN ('planned','in_progress','completed','cancelled'))
);
CREATE TABLE budget_items (
  id INTEGER PRIMARY KEY,
  plan_id INTEGER NOT NULL REFERENCES plans(id) ON DELETE CASCADE,
  campaign_id INTEGER REFERENCES campaigns(id) ON DELETE SET NULL,
  channel TEXT NOT NULL,
  category TEXT NOT NULL,
  planned_cents INTEGER NOT NULL CHECK(planned_cents >= 0),
  actual_cents INTEGER NOT NULL CHECK(actual_cents >= 0)
);
CREATE TABLE reviews (
  id INTEGER PRIMARY KEY,
  plan_id INTEGER NOT NULL REFERENCES plans(id) ON DELETE CASCADE,
  review_date TEXT NOT NULL,
  dependencies TEXT NOT NULL,
  risks TEXT NOT NULL,
  decisions TEXT NOT NULL,
  lessons TEXT NOT NULL,
  action_items TEXT NOT NULL
);
CREATE INDEX goals_plan ON goals(plan_id);
CREATE INDEX audiences_plan ON audiences(plan_id);
CREATE INDEX campaigns_plan ON campaigns(plan_id);
CREATE INDEX activities_plan ON activities(plan_id, date);
CREATE INDEX budget_plan ON budget_items(plan_id);
CREATE INDEX reviews_plan ON reviews(plan_id);
CREATE TABLE publications (
  plan_id INTEGER PRIMARY KEY REFERENCES plans(id) ON DELETE CASCADE,
  payload TEXT NOT NULL,
  revision INTEGER NOT NULL,
  published_at TEXT NOT NULL
);
CREATE TABLE previews (
  token_hash TEXT PRIMARY KEY,
  user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  plan_id INTEGER NOT NULL REFERENCES plans(id) ON DELETE CASCADE,
  revision INTEGER NOT NULL,
  expires_at INTEGER NOT NULL
);

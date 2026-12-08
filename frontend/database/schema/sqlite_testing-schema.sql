CREATE TABLE "migrations"(
  "id" integer primary key autoincrement not null,
  "migration" varchar not null,
  "batch" integer not null
);
CREATE TABLE "users"(
  "id" integer primary key autoincrement not null,
  "name" varchar not null,
  "email" varchar not null,
  "email_verified_at" datetime,
  "password" varchar not null,
  "remember_token" varchar,
  "created_at" datetime,
  "updated_at" datetime,
  "avatar_url" varchar
);
CREATE UNIQUE INDEX "users_email_unique" on "users"("email");
CREATE TABLE "password_reset_tokens"(
  "email" varchar not null,
  "token" varchar not null,
  "created_at" datetime,
  primary key("email")
);
CREATE TABLE "failed_jobs"(
  "id" integer primary key autoincrement not null,
  "uuid" varchar not null,
  "connection" text not null,
  "queue" text not null,
  "payload" text not null,
  "exception" text not null,
  "failed_at" datetime not null default CURRENT_TIMESTAMP
);
CREATE UNIQUE INDEX "failed_jobs_uuid_unique" on "failed_jobs"("uuid");
CREATE TABLE "personal_access_tokens"(
  "id" integer primary key autoincrement not null,
  "tokenable_type" varchar not null,
  "tokenable_id" integer not null,
  "name" varchar not null,
  "token" varchar not null,
  "abilities" text,
  "last_used_at" datetime,
  "expires_at" datetime,
  "created_at" datetime,
  "updated_at" datetime
);
CREATE INDEX "personal_access_tokens_tokenable_type_tokenable_id_index" on "personal_access_tokens"(
  "tokenable_type",
  "tokenable_id"
);
CREATE UNIQUE INDEX "personal_access_tokens_token_unique" on "personal_access_tokens"(
  "token"
);
CREATE TABLE "socialite_users"(
  "id" integer primary key autoincrement not null,
  "user_id" integer not null,
  "provider" varchar not null,
  "provider_id" varchar not null,
  "created_at" datetime,
  "updated_at" datetime
);
CREATE UNIQUE INDEX "socialite_users_provider_provider_id_unique" on "socialite_users"(
  "provider",
  "provider_id"
);
CREATE TABLE "permissions"(
  "id" integer primary key autoincrement not null,
  "name" varchar not null,
  "guard_name" varchar not null,
  "created_at" datetime,
  "updated_at" datetime
);
CREATE UNIQUE INDEX "permissions_name_guard_name_unique" on "permissions"(
  "name",
  "guard_name"
);
CREATE TABLE "roles"(
  "id" integer primary key autoincrement not null,
  "name" varchar not null,
  "guard_name" varchar not null,
  "created_at" datetime,
  "updated_at" datetime
);
CREATE UNIQUE INDEX "roles_name_guard_name_unique" on "roles"(
  "name",
  "guard_name"
);
CREATE TABLE "model_has_permissions"(
  "permission_id" integer not null,
  "model_type" varchar not null,
  "model_id" integer not null,
  foreign key("permission_id") references "permissions"("id") on delete cascade,
  primary key("permission_id", "model_id", "model_type")
);
CREATE INDEX "model_has_permissions_model_id_model_type_index" on "model_has_permissions"(
  "model_id",
  "model_type"
);
CREATE TABLE "model_has_roles"(
  "role_id" integer not null,
  "model_type" varchar not null,
  "model_id" integer not null,
  foreign key("role_id") references "roles"("id") on delete cascade,
  primary key("role_id", "model_id", "model_type")
);
CREATE INDEX "model_has_roles_model_id_model_type_index" on "model_has_roles"(
  "model_id",
  "model_type"
);
CREATE TABLE "role_has_permissions"(
  "permission_id" integer not null,
  "role_id" integer not null,
  foreign key("permission_id") references "permissions"("id") on delete cascade,
  foreign key("role_id") references "roles"("id") on delete cascade,
  primary key("permission_id", "role_id")
);
CREATE TABLE "result_documents"(
  "id" integer primary key autoincrement not null,
  "document_path" varchar not null,
  "input" text not null,
  "application_id" integer not null,
  "created_at" datetime,
  "updated_at" datetime,
  "is_edited" tinyint(1) not null default '0',
  foreign key("application_id") references "applications"("id") on delete cascade
);
CREATE TABLE "application_categories"(
  "id" integer primary key autoincrement not null,
  "name" varchar not null,
  "description" varchar,
  "created_at" datetime,
  "updated_at" datetime
);
CREATE TABLE "applications"(
  "id" integer primary key autoincrement not null,
  "dso_number" integer,
  "description" varchar,
  "status" varchar not null default('open'),
  "advice" text,
  "date" date,
  "original_document_path" varchar,
  "document_path" varchar,
  "created_at" datetime,
  "updated_at" datetime,
  "case_number" varchar,
  "dnkey" integer,
  "applicable_laws" text,
  "street" varchar,
  "house_number" varchar,
  "postal_code" varchar,
  "city" varchar,
  "rule_data_path" varchar,
  "internal_case_number" varchar,
  "application_category_id" integer,
  "application_details" text,
  "relevant_rules" text,
  "is_generating_advice" tinyint(1) not null default '0',
  "advice_generation_failed" tinyint(1) not null default '0',
  "is_fetching_details" tinyint(1) not null default '0',
  "rule_data_recovery_status" varchar,
  "rule_data_recovery_attempts" integer not null default '0',
  "rule_data_retry_at" datetime,
  "rule_data_last_error_code" varchar,
  "rule_data_last_error_at" datetime,
  "artikel_voorstel" text,
  foreign key("application_category_id") references "application_categories"("id")
);
CREATE TABLE "application_advices"(
  "id" integer primary key autoincrement not null,
  "application_id" integer not null,
  "advice_output" text,
  "input_text" text,
  "selected_rules" text,
  "sizing" varchar,
  "activity" varchar,
  "feedback" text,
  "created_at" datetime,
  "updated_at" datetime,
  "existing_eave_height" varchar,
  "new_eave_height" varchar,
  "existing_building_height" varchar,
  "new_building_height" varchar,
  "is_main_building" tinyint(1) not null default '0',
  "is_addition_main_building" tinyint(1) not null default '0',
  "extra_information" text,
  "dakkapel_maten" text,
  "quickscan_request" text,
  foreign key("application_id") references "applications"("id") on delete cascade
);
CREATE UNIQUE INDEX "applications_dnkey_unique" on "applications"("dnkey");
CREATE TABLE "processing_jobs"(
  "id" integer primary key autoincrement not null,
  "application_id" integer not null,
  "job_type" varchar,
  "status" varchar not null default 'pending',
  "error_message" varchar,
  "created_at" datetime,
  "updated_at" datetime,
  foreign key("application_id") references "applications"("id") on delete cascade
);
CREATE INDEX "applications_rule_data_recovery_status_index" on "applications"(
  "rule_data_recovery_status"
);
CREATE INDEX "applications_rule_data_retry_at_index" on "applications"(
  "rule_data_retry_at"
);
CREATE TABLE "advice_feedbacks"(
  "id" integer primary key autoincrement not null,
  "application_advice_id" integer not null,
  "user_id" integer,
  "body" text not null,
  "created_at" datetime,
  "updated_at" datetime,
  foreign key("application_advice_id") references "application_advices"("id") on delete cascade,
  foreign key("user_id") references "users"("id") on delete set null
);

INSERT INTO migrations VALUES(1,'2014_10_12_000000_create_users_table',1);
INSERT INTO migrations VALUES(2,'2014_10_12_100000_create_password_reset_tokens_table',1);
INSERT INTO migrations VALUES(3,'2019_08_19_000000_create_failed_jobs_table',1);
INSERT INTO migrations VALUES(4,'2019_12_14_000001_create_personal_access_tokens_table',1);
INSERT INTO migrations VALUES(5,'2024_02_09_143922_create_socialite_users_table',1);
INSERT INTO migrations VALUES(6,'2024_12_13_155710_create_permission_tables',1);
INSERT INTO migrations VALUES(7,'2025_02_19_110025_create_locations_table',1);
INSERT INTO migrations VALUES(8,'2025_02_19_125516_create_applications_table',1);
INSERT INTO migrations VALUES(9,'2025_02_24_105006_add_case_number_to_application',1);
INSERT INTO migrations VALUES(10,'2025_02_25_140254_update_application_advice_type',1);
INSERT INTO migrations VALUES(11,'2025_02_25_150626_update_advice_from_applications',1);
INSERT INTO migrations VALUES(12,'2025_02_26_085737_update_application_with_rule_data_path',1);
INSERT INTO migrations VALUES(13,'2025_02_26_091416_create_result_documents_table',1);
INSERT INTO migrations VALUES(14,'2025_02_26_121346_add_extra_columns_to_applicatinos',1);
INSERT INTO migrations VALUES(15,'2025_03_05_081248_create_application_categories_table',1);
INSERT INTO migrations VALUES(16,'2025_03_25_152852_add_edit_flag_to_documents',1);
INSERT INTO migrations VALUES(17,'2025_03_28_090617_add_application_advices',1);
INSERT INTO migrations VALUES(18,'2025_04_01_092338_add_avatar_url_to_users',1);
INSERT INTO migrations VALUES(19,'2025_04_07_135936_update_application_table',1);
INSERT INTO migrations VALUES(20,'2025_04_23_082535_add_application_details_to_application_table',1);
INSERT INTO migrations VALUES(21,'2025_04_23_134910_create_processing_jobs_table',1);
INSERT INTO migrations VALUES(22,'2025_04_25_082535_add_relevant_rules_to_application_table',1);
INSERT INTO migrations VALUES(23,'2025_07_23_124705_add_sizing_fields_to_application_advices',1);
INSERT INTO migrations VALUES(24,'2026_05_18_080119_add_is_generating_advice_to_applications',1);
INSERT INTO migrations VALUES(25,'2026_05_18_101429_add_advice_generation_failed_to_applications',1);
INSERT INTO migrations VALUES(26,'2026_05_18_115825_add_is_fetching_details_to_applications',1);
INSERT INTO migrations VALUES(27,'2026_08_03_120000_add_rule_data_recovery_state_to_applications',1);
INSERT INTO migrations VALUES(28,'2026_10_15_120000_add_dakkapel_maten_to_application_advices',1);
INSERT INTO migrations VALUES(29,'2026_10_15_130000_add_artikel_voorstel_to_applications',1);
INSERT INTO migrations VALUES(30,'2026_10_22_120000_add_advice_feedbacks_and_quickscan_request',1);

-- Default lookup data. Safe to customise afterwards from the UI.
SET NAMES utf8mb4;

INSERT INTO roles (name, description, color, permissions, is_system, sort_order) VALUES
 ('Administrator', 'Full access to everything', '#d63939', '["*"]', 1, 1),
 ('Manager', 'Runs projects, assets and maintenance', '#066fd1', '["projects.view","projects.create","projects.edit","projects.delete","projects.assets","projects.crew","projects.finance","projects.settings","clients.manage","locations.manage","assets.view","assets.create","assets.edit","assets.delete","assets.settings","maintenance.view","maintenance.create","maintenance.edit","maintenance.settings","people.view","training.manage","cms.view","cms.edit","reports.view","reports.export"]', 0, 2),
 ('Crew', 'Standard team member', '#2fb344', '["projects.view","assets.view","maintenance.view","maintenance.create","people.view","cms.view"]', 0, 3);

INSERT INTO project_statuses (name, description, color, assets_released, is_cancelled, sort_order) VALUES
 ('Enquiry',     'Initial enquiry from a client', '#868e96', 1, 0, 1),
 ('Provisional', 'Pencilled in',                  '#f59f00', 0, 0, 2),
 ('Confirmed',   'Confirmed by the client',       '#066fd1', 0, 0, 3),
 ('Prepping',    'Kit being prepared',            '#ae3ec9', 0, 0, 4),
 ('Dispatched',  'Kit is out',                    '#f76707', 0, 0, 5),
 ('Returned',    'Kit back in the warehouse',     '#2fb344', 1, 0, 6),
 ('Cancelled',   'Project cancelled',             '#d63939', 1, 1, 7);

INSERT INTO project_types (name, color, uses_assets, uses_crew, uses_finance, uses_files, sort_order) VALUES
 ('Full Service', '#066fd1', 1, 1, 1, 1, 1),
 ('Dry Hire',     '#2fb344', 1, 0, 1, 1, 2),
 ('Crew Only',    '#f76707', 0, 1, 1, 1, 3),
 ('Internal',     '#868e96', 1, 1, 0, 1, 4);

INSERT INTO assignment_statuses (name, color, sort_order) VALUES
 ('Pending pick',  '#868e96', 1),
 ('Picked',        '#f59f00', 2),
 ('Prepped',       '#ae3ec9', 3),
 ('Tested',        '#4263eb', 4),
 ('Dispatched',    '#f76707', 5),
 ('Awaiting check-in', '#d63939', 6),
 ('Checked in',    '#2fb344', 7);

INSERT INTO asset_categories (name, icon, color, sort_order) VALUES
 ('Lighting', 'bulb',       '#f59f00', 1),
 ('Sound',    'volume',     '#066fd1', 2),
 ('Video',    'device-tv',  '#ae3ec9', 3),
 ('Staging',  'stairs',     '#f76707', 4),
 ('Power',    'plug',       '#d63939', 5),
 ('Rigging',  'link',       '#0ca678', 6),
 ('Cables',   'route',      '#868e96', 7);

INSERT INTO maintenance_statuses (name, color, is_closed, sort_order) VALUES
 ('Reported',         '#d63939', 0, 1),
 ('Investigating',    '#f59f00', 0, 2),
 ('Awaiting parts',   '#ae3ec9', 0, 3),
 ('In repair',        '#066fd1', 0, 4),
 ('Resolved',         '#2fb344', 1, 5),
 ('Written off',      '#868e96', 1, 6);

INSERT INTO positions (name, description, color, sort_order) VALUES
 ('Head of Lighting', NULL, '#f59f00', 1),
 ('Head of Sound',    NULL, '#066fd1', 2),
 ('Technician',       NULL, '#2fb344', 3),
 ('Volunteer',        NULL, '#868e96', 4);

INSERT INTO settings (`key`, `value`) VALUES
 ('business.name', 'My Rental Co'),
 ('business.currency', 'GBP'),
 ('business.currency_symbol', '£'),
 ('business.timezone', 'Europe/London'),
 ('business.date_format', 'd M Y'),
 ('assets.tag_prefix', 'A-'),
 ('assets.tag_padding', '4');

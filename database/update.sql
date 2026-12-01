ALTER TABLE user ADD COLUMN passport_number varchar(40) CHARACTER SET utf8 COLLATE utf8_general_ci NOT NULL DEFAULT '' AFTER wjpf_email;

CREATE TABLE association_link (
  id              int NOT NULL auto_increment,
  association_id  int NOT NULL,
  link_type       int NOT NULL,
  url             varchar(500) CHARACTER SET utf8 COLLATE utf8_general_ci NOT NULL DEFAULT '',
  PRIMARY KEY (id),
  constraint `fk_association_link_association`
    foreign key (association_id) references association (id) on delete cascade
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE news (
  id          int NOT NULL auto_increment,
  title       varchar(255) CHARACTER SET utf8 COLLATE utf8_general_ci NOT NULL,
  content     TEXT CHARACTER SET utf8 COLLATE utf8_general_ci,
  news_date   DATE DEFAULT NULL,
  status      int DEFAULT 1 NOT NULL,
  author_id   int,
  created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE association_admin
(
    id                  int NOT NULL auto_increment,
    association_id    	int NOT  null,
    user_id             int NOT NULL,
    role                varchar(255) CHARACTER SET utf8 COLLATE utf8_general_ci,
    contact_person  	tinyint(1) DEFAULT 0 NOT NULL,

    PRIMARY KEY (id),
    constraint `fk_association_admin_association` foreign key (association_id) references association (id) on delete cascade,
    constraint `fk_association_admin_user` foreign key (user_id) references user (id) on delete cascade
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

ALTER TABLE appointment ADD COLUMN association_id int NULL AFTER author_id;
ALTER TABLE appointment ADD CONSTRAINT `fk_appointment_association` FOREIGN KEY (association_id) REFERENCES association (id) ON DELETE SET NULL;

-- Import of events from jigsawevent
ALTER TABLE appointment
  ADD COLUMN source varchar(20) NOT NULL DEFAULT 'manual',
  ADD COLUMN external_id int NULL,
  ADD COLUMN sync_status tinyint NOT NULL DEFAULT 1, -- 1 active, 2 cancelled, 3 withdrawn
  ADD COLUMN hidden tinyint(1) NOT NULL DEFAULT 0,
  ADD COLUMN synced_at DATETIME NULL,
  ADD UNIQUE KEY uq_appointment_source (source, external_id);

-- Save the date popup
ALTER TABLE appointment
  ADD COLUMN save_the_date tinyint(1) NOT NULL DEFAULT 0,
  ADD COLUMN organizer varchar(255) NOT NULL DEFAULT '';

CREATE DATABASE IF NOT EXISTS mafia_game CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE mafia_game;

CREATE TABLE games (
  id INT AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(8) UNIQUE,
  phase ENUM('waiting','night','day','ended') DEFAULT 'waiting',
  day_number INT DEFAULT 0,
  host_player_id INT NULL,
  winner ENUM('none','mafia','citizens') DEFAULT 'none',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

CREATE TABLE players (
  id INT AUTO_INCREMENT PRIMARY KEY,
  game_id INT NOT NULL,
  name VARCHAR(50) NOT NULL,
  avatar_url VARCHAR(255) NULL,
  secret_token VARCHAR(64) NOT NULL,
  role ENUM('mafia','doctor','detective','citizen') DEFAULT 'citizen',
  is_alive TINYINT(1) DEFAULT 1,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX (game_id),
  UNIQUE KEY uniq_token (secret_token),
  FOREIGN KEY (game_id) REFERENCES games(id) ON DELETE CASCADE
);

CREATE TABLE events (
  id INT AUTO_INCREMENT PRIMARY KEY,
  game_id INT NOT NULL,
  day_number INT DEFAULT 0,
  type ENUM('narrator','private','system') DEFAULT 'narrator',
  message TEXT NOT NULL,
  recipient_player_id INT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX (game_id, day_number),
  FOREIGN KEY (game_id) REFERENCES games(id) ON DELETE CASCADE
);

CREATE TABLE night_actions (
  id INT AUTO_INCREMENT PRIMARY KEY,
  game_id INT NOT NULL,
  day_number INT NOT NULL,
  actor_player_id INT NOT NULL,
  action_type ENUM('mafia_kill','doctor_save','detective_check') NOT NULL,
  target_player_id INT NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_actor (game_id, day_number, actor_player_id, action_type),
  INDEX (game_id, day_number),
  FOREIGN KEY (game_id) REFERENCES games(id) ON DELETE CASCADE
);

CREATE TABLE day_votes (
  id INT AUTO_INCREMENT PRIMARY KEY,
  game_id INT NOT NULL,
  day_number INT NOT NULL,
  voter_player_id INT NOT NULL,
  target_player_id INT NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_vote (game_id, day_number, voter_player_id),
  INDEX (game_id, day_number),
  FOREIGN KEY (game_id) REFERENCES games(id) ON DELETE CASCADE
);

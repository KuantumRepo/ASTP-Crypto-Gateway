-- Sentinel. MySQL's entrypoint runs the files in this directory in
-- alphabetical order, so the existence of this table means every preceding
-- import finished. run_docker.sh polls for it rather than guessing at a sleep,
-- because the V6 schema dump is 1.5 MB and its import time varies.

CREATE TABLE IF NOT EXISTS `crypto_harness_ready` (
  `id` tinyint NOT NULL,
  `note` varchar(64) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

INSERT INTO `crypto_harness_ready` (`id`, `note`) VALUES (1, 'schema+addon+fixture imported')
ON DUPLICATE KEY UPDATE `note` = VALUES(`note`);

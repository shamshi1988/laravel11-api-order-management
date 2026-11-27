-- Separate database for the PHPUnit suite (real MySQL so row locks behave like production)
CREATE DATABASE IF NOT EXISTS order_mgt_test;
GRANT ALL PRIVILEGES ON order_mgt_test.* TO 'order_mgt'@'%';
FLUSH PRIVILEGES;

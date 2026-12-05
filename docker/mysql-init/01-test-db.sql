CREATE DATABASE IF NOT EXISTS notebook_test CHARACTER SET utf8mb4;
GRANT ALL PRIVILEGES ON notebook_test.* TO 'notebook'@'%';
-- The parallel UI test runner (bin/test-ui.php) uses one database per worker: notebook_test_1, notebook_test_2, ...
GRANT ALL PRIVILEGES ON `notebook\_test\_%`.* TO 'notebook'@'%';

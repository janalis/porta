Feature: The changes under review
  The Review view starts from the changes, with or without a review: every
  changed file is in one scroll beside a tree of them, production code first,
  then tests, then the rest. It shows the branch's review when there is one,
  else what is not committed, else the last commit. A file read is marked as
  viewed and folds away until it changes again.

  Background:
    Given a PHP project
    And the bundled plugins "review" are enabled
    And the project configuration:
      """
      {"plugins": {"review": {"provider": "local"}}}
      """
    And a file ".gitignore" containing:
      """
      .porta/
      .porta.json
      """
    And a file "src/Cart.php" containing:
      """
      <?php
      $total = 0;
      """
    And a file "tests/CartTest.php" containing:
      """
      <?php
      $expected = 0;
      """
    And a git repository with everything committed

  Scenario: What is not committed, in one scroll
    Given a file "src/Cart.php" containing:
      """
      <?php
      $total = 1;
      """
    And a file "tests/CartTest.php" containing:
      """
      <?php
      $expected = 1;
      """
    When I start the app in a 140x40 terminal with the arguments "src/Cart.php"
    And I use the action "review:open"
    Then I should see "Local changes"
    And I should see "0/2 viewed"
    And I should see "+$total = 1;"
    And I should see "+$expected = 1;"
    And I should see "Production  +1 -1"
    When I press "v"
    Then I should see "1/2 viewed"
    And I should not see "+$total = 1;"
    When I press "p"
    And I press "z"
    Then I should see "+$total = 1;"

  Scenario: On a clean tree, the last commit
    When I start the app in a 140x40 terminal with the arguments "src/Cart.php"
    And I use the action "review:open"
    Then I should see "+$expected = 0;"
    And I should see "No review for this branch"

  Scenario: A first comment on local changes starts a local review
    Given a file "src/Cart.php" containing:
      """
      <?php
      $total = 1;
      """
    When I start the app in a 140x40 terminal with the arguments "src/Cart.php"
    And I use the action "review:open"
    Then I should see "+$total = 1;"
    When I press "Tab"
    And I press "]"
    And I press "Down"
    And I press "c"
    Then I should see "New comment on src/Cart.php:2"
    When I type "Why one?"
    And I press "Ctrl+Enter"
    Then I should see "Review (1 open)"
    And I should see "✎ L2"

  @setting:review.diffSplit
  Scenario: The old text beside the new
    Given a file "src/Cart.php" containing:
      """
      <?php
      $total = 1;
      """
    When I start the app in a 160x40 terminal with the arguments "src/Cart.php"
    And I use the action "review:open"
    Then I should see "+$total = 1;"
    When I press "s"
    Then I should see "[S split]"
    And the "review" plugin setting "diffSplit" should be "true"

  Scenario: On a narrow terminal the pane with the keys has the room
    Given a file "src/Cart.php" containing:
      """
      <?php
      $total = 1;
      """
    When I start the app in a 80x24 terminal with the arguments "src/Cart.php"
    And I use the action "review:open"
    Then I should see "No review for this branch"
    And I should not see "+$total = 1;"
    When I click on the text "Diff ›"
    Then I should see "+$total = 1;"
    And I should see "‹ Files"
    And I should not see "No review for this branch"
    When I press "Tab"
    Then I should see "No review for this branch"

  Scenario: From one conversation to the next
    Given a file ".porta/reviews/agent/t1/thread.json" containing:
      """
      {"path": "src/Cart.php", "line": 2}
      """
    And a file ".porta/reviews/agent/t1/1--bot.md" containing "First?"
    And a file ".porta/reviews/agent/t2/thread.json" containing:
      """
      {"path": "tests/CartTest.php", "line": 2}
      """
    And a file ".porta/reviews/agent/t2/1--bot.md" containing "Second?"
    When I start the app in a 140x40 terminal with the arguments "src/Cart.php"
    And I use the action "review:open"
    Then I should see "Second?"
    When I press "Shift+N"
    And I press "Shift+N"
    And I press "Tab"
    And I press "r"
    Then I should see "Reply to bot on tests/CartTest.php"

  Scenario: The local changes, though there is a review
    Given a file ".porta/reviews/agent/t1/thread.json" containing:
      """
      {"path": "src/Cart.php", "line": 2}
      """
    And a file ".porta/reviews/agent/t1/1--bot.md" containing "First?"
    And a file "tests/CartTest.php" containing:
      """
      <?php
      $expected = 1;
      """
    When I start the app in a 140x40 terminal with the arguments "src/Cart.php"
    And I use the action "review:choose"
    And I should see "Show which review?"
    And I type "Local changes"
    And I press "Enter"
    Then I should see "0/1 viewed"
    And I should see "+$expected = 1;"
    And I should not see "First?"

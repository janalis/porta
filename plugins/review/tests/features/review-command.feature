@process
Feature: Opening the review from a shell
  `porta review` opens Porta on the Review view, on what its words name: a
  branch, a commit, a pull request's number, or whatever there is to review.
  The names of its other actions stay commands an agent can run anywhere.

  Background:
    Given a PHP project
    And the environment variable "PORTA_HOME" is "%workspace%/home"
    And a directory "home"
    And a file ".gitignore" containing:
      """
      .porta/
      home/
      """
    And a file "src/Cart.php" containing:
      """
      <?php
      $total = 0;
      """
    And a git repository with everything committed
    And the Welcome was already seen
    And the bundled plugins "diff, git" are enabled

  Scenario: On nothing in particular, what is not committed
    Given a file "src/Cart.php" containing:
      """
      <?php
      $total = 1;
      """
    When I start the app with the arguments "review"
    Then I should eventually see "Local changes"
    And I should see "Cart.php"

  Scenario: On a commit, and Esc is the IDE
    When I start the app with the arguments "review HEAD"
    Then I should eventually see "$total = 0;"
    When I press "Escape"
    Then I should not see "$total = 0;"
    And I should see "File"

  Scenario: On another branch
    Given git "branch base" was run
    When I start the app with the arguments "review base"
    Then I should eventually see "This branch against base"

  Scenario: A name nothing answers to opens nothing
    When I start the app with the arguments "review nowhere"
    Then I should see "Unknown action"

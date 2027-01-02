Feature: Linting and fixing RHP with rhp
  RHP: Lint Current File publishes what `rhp lint --check` finds as editor
  diagnostics; RHP: Fix Current File has rhp rewrite the file and puts the
  result in the buffer, one undo away, unless the file does not parse. Lint on
  save runs the first on each save. The binary is the one the setting names,
  else the PATH.

  Background:
    Given a PHP project
    And the bundled plugin "rhp" is enabled
    And only the stand-ins are on the PATH
    And the project configuration:
      """
      {"settings": {"diagnosticMessages": "inline"}}
      """
    And a file "a.rhp" containing:
      """
      $a = 1;
      """
    And a stand-in "rhp" on the PATH doing:
      """
      $file = $argv[count($argv) - 1];
      $broken = str_contains(file_get_contents($file), 'broken');
      if (!in_array('--check', $argv, true)) {
          file_put_contents($file, file_get_contents($file)."// fixed\n");
      }
      echo json_encode(['issues' => [[
          'level' => 'error',
          'code' => $broken ? 'parse-error' : 'test-rule',
          'message' => $broken ? 'Parse error at 0:1:1-0:1: Cannot read this' : 'Bad thing',
          'line' => 1,
          'column' => 1,
      ]]]);
      exit(1);
      """

  Scenario: Linting publishes the findings as diagnostics
    Given I start the app with the arguments "a.rhp"
    When I use the action "rhp:lint"
    Then I should see "Bad thing"
    And I should see "rhp: 1 issue in a.rhp"

  Scenario: Fixing puts the fixed file in the buffer, one undo away
    Given I start the app with the arguments "a.rhp"
    When I use the action "rhp:fix"
    Then the editor should contain "// fixed"
    And I should see "rhp: fixed a.rhp"
    When I use the action "undo"
    Then the editor should not contain "// fixed"

  Scenario: A file with a syntax error is reported and not rewritten
    Given a file "a.rhp" containing:
      """
      broken (
      """
    And I start the app with the arguments "a.rhp"
    When I use the action "rhp:fix"
    Then I should see "rhp: a.rhp has a syntax error"
    And I should see "Cannot read this"
    And the file "a.rhp" should not contain "// fixed"

  Scenario: Lint on save, switched on from the palette, lints each save
    Given I start the app with the arguments "a.rhp"
    When I use the action "rhp:toggle-auto-lint"
    Then I should see "rhp lint on save: on"
    And the project configuration should have "plugins.rhp.autoLint" set to "true"
    When I use the action "save"
    Then I should see "Bad thing"

  @setting:rhp.autoLint
  Scenario: With Lint on save set in .porta.json, a save lints the file and leaves it as it is
    Given the plugin setting "rhp.autoLint" is "true"
    And I start the app with the arguments "a.rhp"
    When I use the action "save"
    Then I should see "Bad thing"
    And the file "a.rhp" should not contain "// fixed"

  @setting:rhp.languageServer
  Scenario: With the language server on, a save leaves the linting to it
    Given the plugin setting "rhp.autoLint" is "true"
    And the plugin setting "rhp.languageServer" is "true"
    And a stand-in "rhp" on the PATH doing:
      """
      if ('lsp' === $argv[1]) { touch(__DIR__.'/../server-started'); while (false !== fgets(STDIN)); exit(0); }
      touch(__DIR__.'/../linted');
      """
    And I start the app with the arguments "a.rhp"
    Then the file "server-started" should exist
    When I use the action "save"
    Then the file "linted" should not exist

  @setting:rhp.binary
  Scenario: The rhp binary setting names the executable that runs
    Given an executable "tools/my-rhp" doing:
      """
      echo json_encode(['issues' => [['level' => 'warning', 'code' => 'r', 'message' => 'From the setting', 'line' => 1, 'column' => 1]]]);
      exit(1);
      """
    And the plugin setting "rhp.binary" is "%workspace%/tools/my-rhp"
    And I start the app with the arguments "a.rhp"
    When I use the action "rhp:lint"
    Then I should see "From the setting"
    And I should not see "Bad thing"

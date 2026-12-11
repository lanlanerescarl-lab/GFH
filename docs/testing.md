# Testing

GFH uses PHPUnit 11. Tests live in `tests/`:

| Folder | Needs a database | What it covers |
| --- | --- | --- |
| `tests/Unit` | No | Config parsing, connection strings and encryption, the router, CSRF, password rules |
| `tests/Database` | Yes (two throwaway databases) | Migrator rules, permissions, sign-in and lockout, accounts, reset links, customer access |

## One-time setup (database tests)

1. Create two **empty** databases whose names end in `_test`. The tests refuse to run against any other name.
   ```powershell
   createdb -h localhost -U postgres gfh_core_test
   createdb -h localhost -U postgres gfh_org_test
   ```
2. Let the migrator role create tables in them (the roles must already exist: see `database/roles/README.md`):
   ```powershell
   psql -h localhost -U postgres -d gfh_core_test -f database/roles/02_prepare_database.sql
   psql -h localhost -U postgres -d gfh_org_test  -f database/roles/02_prepare_database.sql
   ```
3. Point the tests at them. Use the migrator role's password (set in this PowerShell window only):
   ```powershell
   $env:GFH_TEST_CORE_URL = "postgresql://gfh_migrator:YOUR_MIGRATOR_PASSWORD@127.0.0.1:5432/gfh_core_test?sslmode=prefer"
   $env:GFH_TEST_ORG_URL  = "postgresql://gfh_migrator:YOUR_MIGRATOR_PASSWORD@127.0.0.1:5432/gfh_org_test?sslmode=prefer"
   ```
   The first run applies the migrations to these databases. Without the two variables, the database tests are skipped.
4. For Super Admin reader tests (Batch SA.3a-1 onward), apply `04_grant_org.sql` once on `gfh_org_test` (after the migrations have run at least once so `org_contract` exists) and also set `GFH_TEST_READER_URL` using the `gfh_reader` password:
   ```powershell
   psql -h localhost -U postgres -d gfh_org_test -f database/roles/04_grant_org.sql
   $env:GFH_TEST_READER_URL = "postgresql://gfh_reader:YOUR_READER_PASSWORD@127.0.0.1:5432/gfh_org_test?sslmode=prefer"
   ```
   Without `GFH_TEST_READER_URL`, the live `gfh_reader` test in `SuperAdminBatch3a1Test` is skipped while all other SA.3a-1 unit and database tests still run.

## Getting PHPUnit

PHPUnit needs PHP 8.2+ with the `dom`, `json`, `libxml`, `mbstring`, `tokenizer`, `xml` and `xmlwriter` extensions
(check with `php -m`; enable missing ones in `php.ini`).

- **Without Composer (simplest):** download `phpunit-11.phar` from https://phar.phpunit.de/phpunit-11.phar, save it in the project root as `phpunit.phar`.
  This is a development tool only; the application itself never makes external requests.
- **With Composer:** `composer install`, then use `php vendor/bin/phpunit` instead of `php phpunit.phar`.

## Running

```powershell
php phpunit.phar --testsuite unit        # no database needed
php phpunit.phar --testsuite database    # needs the two test databases
php phpunit.phar                         # everything
php phpunit.phar --filter testCashierCannotEditProductsOrPrices
```

Every database test runs inside a transaction that is rolled back, so tests do not affect each other or leave data behind.

The full suite needs more than PHP's default 128 MB memory limit (the whole run peaks at about 146 MB), so `phpunit.xml.dist` raises the limit to 1 GB for the run and no flag is needed. If a run stops with `Allowed memory size ... exhausted`, run it as `php -d memory_limit=1G phpunit.phar`. The database tests skip themselves unless `GFH_TEST_CORE_URL` and `GFH_TEST_ORG_URL` are set in the same PowerShell window: a result with hundreds of skipped tests means the variables were not set, not that the code is broken.

### JavaScript tests (the POS app)

The POS app's and the Shop's pure modules are tested with Node's built-in runner (no package to install). The test files are in `tests/js` and import the modules in `templates/pos/assets/js` and `templates/shop/assets/js`.

**Supported Node versions: 18, 20 and 22.** The scripts are ES modules in `.js` files, and Node 22 guesses that on its own while Node 18 and 20.16 do not (they load a `.js` file as CommonJS unless a `package.json` above it says `"type": "module"`). So every folder Node imports from is marked: `tests/js/package.json`, `templates/pos/assets/js/package.json` and `templates/shop/assets/js/package.json` each hold `{"type": "module"}`. They are only for Node: the browser loads the scripts with `<script type="module">`, the file names and script addresses are unchanged, and `bin/publish-assets.php` skips a `package.json` (it lists it as `skipped ... (file type not allowed)`, like the POS one), so none of them reaches `public/assets`. `tests/js/module-marker.test.js` reads the files itself and fails when a Shop or POS script uses `import` or `export` with no marker above it, which a run on Node 22 alone would not notice. Do not fix a load failure with `--experimental-detect-module`; add or repair the marker.

To check the detection guess is not hiding a problem, also run `node --no-experimental-detect-module --test` on Node 22: it must end with the same counts as the plain command. One known exception on Node 18: `tests/js/format.test.js` "a new sale id is a version 4 UUID, also without crypto.randomUUID" fails there, because that test calls the POS `newSaleId()` with the default `globalThis.crypto`, which Node 18 does not define (it is not a Shop test and the browser has it).

```powershell
node --test    # from the project root: finds every *.test.js on every Node version (18 and newer)
```

Do not pass `tests/js/*.test.js`. PowerShell does not expand the `*`, and Node 18 and 20 do not expand it either (`Could not find ...\*.test.js`). Node 22 also treats a bare folder name as a file. The plain command works everywhere.

## Stage 2 acceptance rules and the tests that check them

| Rule | Test |
| --- | --- |
| A Cashier cannot edit products or prices | `PermissionTest::testCashierCannotEditProductsOrPrices` |
| A customer cannot read another customer's orders | `CustomerAccessTest::testACustomerCanOnlyReadTheirOwnOrders` |
| Super Admin accounts have no write access to organization operations | `PermissionTest::testSuperAdminHasNoWriteAccessToOperations` |
| A user with no membership gets a refusal | `PermissionTest::testNoMembershipMeansRefusal` |
| An organization Admin cannot create an Admin or Manager | `AccountServiceTest::testAnAdminCannotCreateAdminOrManagerAccounts` |
| ...cannot touch another organization's members | `AccountServiceTest::testAnAdminCannotTouchAnotherOrganizationsMembers` |
| ...cannot change the password or profile of someone who belongs to another organization | `AccountServiceTest::testAnAdminCannotChangeTheProfileOrPasswordOfSomeoneWhoBelongsToAnotherOrganization` |
| ...may add an existing email without changing its password or profile | `AccountServiceTest::testAddingAnExistingEmailAddsOnlyAMembership` |
| Failed sign-ins never reveal which part was wrong | `AuthServiceTest::testFailedSignInsNeverRevealWhichPartWasWrong`, `testRepeatedFailuresLockSignInWithOneSharedMessage` |

## Stage 3 acceptance rules and the tests that check them

| Rule | Test |
| --- | --- |
| VAT is right to the cent | `PricingMathTest::testVatIsExtractedAtTwelvePercentToTheCent`, `testVatAddsBackUp...` (every amount up to 50.00) |
| Tier prices follow their basis | `PricingMathTest::testTiersApplyByTheirBasis...`, `OrderTest::testPricesAndTotalsAreRecomputedOnTheServer` |
| Weighted-average cost across receipts, including nothing on hand | `InventoryTest::testWeightedAverageCostAcrossSeveralReceipts`, `testWithNothingOnHandTheNewCostBecomesTheAverage` |
| A conversion is not a purchase | `InventoryTest::testAConversionMovesStockAndCostAndIsNotAPurchase` |
| Reservations expire and release stock | `InventoryTest::testReservationsHoldStockAndReleaseWhenTheyExpire` |
| A POS sale uploaded twice creates one sale | `PosTest::testASaleUploadedTwiceCreatesOneSaleAndOneSetOfMovements` |
| An oversell is kept and flagged needs_review | `PosTest::testAnOversellIsKeptAndFlaggedForReviewNotRejected` |
| The progress path follows applies_when | `OrderTest::testTheProgressPathIncludesOnlyTheStepsThatFitTheOrder` |
| Payment status goes unpaid, deposit_paid, paid; overpayment refused | `OrderTest::testPaymentStatusGoesUnpaidDepositPaidPaid...` |
| Progress and payment change independently | `OrderTest::testProgressAndPaymentStatusChangeIndependently` |
| Every endpoint checks can() | `ApiAuthorizationTest` (scans the controllers and the routes) |

Also covered: catalog filters, brand and category rules, attribute validation, photo upload and re-encoding (needs `gd`),
procurement receiving with batches and rejected quantities, shifts and expected cash, and the dashboard figures.

Stage 1 rules are covered by `MigratorTest` (runs once, runs twice changes nothing, a modified applied migration is refused).

## Stage 4 acceptance rules and the tests that check them

| Rule | Test |
| --- | --- |
| Three token sets (`admin`, `shop`, `pos`) defined as CSS variables overridable by branding | `TemplateShellTest::testEachAppHasATokenSetOfVariablesThatBrandingCanOverride`, `BrandingCssTest` |
| Self-hosted fonts (`Inter`, `Source Serif 4`) and locally vendored Chart.js (`v4.4.8`, MIT) | `TemplateShellTest::testSelfHostedFontsAreDeclaredAndVendored` |
| Admin sidebar filtered by `PermissionService::can()` and extended via `navigation.admin` hook | `AdminNavigationTest` |
| A sidebar item may name the action it needs (`action`, default `view`); Team and Settings need `edit`, so a Manager is not shown links that answer 403; an extension item can set `action` too | `AdminNavigationTest::testTeamAndSettingsAreShownOnlyToPeopleWhoMayEditThem`, `AdminNavigationTest::testAnExtensionItemCanNameTheActionItNeedsAndAnUnknownActionFallsBackToView` |
| UI kit page (`/{org}/admin/ui-kit`) refuses signed-out users and renders all components with labels and keyboard attributes | `UiKitPageTest` |
| No request goes to an external host in `templates/` or `public/assets/` | `NoExternalHostsTest` |

## Stage 5 acceptance rules and the tests that check them

| Rule | Test |
| --- | --- |
| Every Admin GET page (Dashboard, Inventory x3, Products x3, Brands, Categories, Procurement x5, Orders x2, Customers, Reports, Team x3, Settings hub, Branches x3, Terminals x3, POS sales x2, UI kit) renders 200 through the real `App` + `Router` + `core/routes.php` + middleware stack without 500s, unexpected 404s, PHP warnings or unbound route variables | `AdminRouterSmokeTest::testSignedInAdminCanLoadEveryAdminGetPageWithoutErrors` |
| `PermissionService::can()` checked on every Admin Dashboard, Inventory, Products, Brands, Categories, Procurement, Orders, Customers and POS Sales action (signed-out -> 401; unauthorized role / view-only on edit or archive -> 403) | `AdminBatch51Test::testDashboardEnforcesPermissionsAndRendersGrossProfitFirstWithWidgetsHook`, `AdminBatch51Test::testInventoryControllerEnforcesPermissionsValidatesFormsAndSupportsListQueries`, `AdminBatch52Test::testPermissionsAndFiltersOnProductsBrandsAndCategories`, `AdminBatch52Test::testBrandAndCategoryRulesPermissionsAndLogoUpload`, `AdminBatch53Test` |
| Reason required on inventory adjustments and write-offs; rejected forms return 422 with inline field errors (`aria-invalid="true"`, `.field-error`) | `AdminBatch51Test::testInventoryControllerEnforcesPermissionsValidatesFormsAndSupportsListQueries`, `InventoryTest` |
| State-changing Admin POST routes register `CsrfMiddleware` and reject missing/invalid `_csrf` tokens with 403 while accepting valid tokens | `AdminRouteSecurityTest::testEveryStateChangingAdminRouteRequiresTheCsrfToken`, `AdminRouteSecurityTest::testEveryAdminRouteExceptSignInAndOutRequiresASignedInStaffMember`, `AdminBatch51Test::testCsrfMiddlewareBlocksStateChangeWithoutValidToken`, `AdminBatch52Test::testCsrfMiddlewareBlocksProductStateChangeWithoutToken` |
| Server-side validation renders inline field errors on Product, Variant, Tier, Photo, Brand, Category, Supplier, Purchase Order (create + receive line/batch errors), Order (payment & cancel), POS resolve and `validation.attributes` forms | `AdminBatch52Test::testProductEditingVariantsTiersPriceHistoryPhotosAndHooks`, `AdminBatch52Test::testBrandAndCategoryRulesPermissionsAndLogoUpload`, `AdminBatch53Test`, `CatalogTest` |
| Every list supports `ListQuery` search (`q`), `sort`, filters and pagination (`page`, `per_page`) matching `docs/api.md` | `AdminBatch51Test`, `AdminBatch52Test`, `AdminBatch53Test` |
| Brands/categories: `edit` creates/renames/uploads logo; `delete` archives/restores; in-use refuses archive (409); `GFH` prefix refused (422) | `AdminBatch52Test::testBrandAndCategoryRulesPermissionsAndLogoUpload`, `CatalogTest` |
| Suppliers (`procurement:view/edit`): list search/sort/filter, create/edit validation (422) and active/inactive toggle | `AdminBatch53Test::testSuppliersPermissionsFiltersValidationAndDeactivation`, `ProcurementTest::testSuppliersAreValidatedAndUnique` |
| PO receive flow: stock increases by accepted qty only; rejected qty stays out of stock; weighted-average cost updates; batch code and `expires_on` stored; over-receiving refused (422); second receive of a fully received line or PO refused (422) | `AdminBatch53Test::testPurchaseOrdersCreateSendCancelAndReceiveWithRejectedAndBatchCapture`, `ProcurementTest::testReceivingUpdatesStockAndAverageCostAndRecordsRejectedQuantities`, `ProcurementTest::testAnAveragePriceBuildsAcrossPurchaseOrders` |
| Orders: list/detail keep progress independent of payment status, render paid & delivery details (`paid_at`), enforce reference & overpayment validation (422), require reason to cancel and render `order.detail.panels` hook | `AdminBatch53Test::testOrdersListDetailProgressPaymentCancelAndExtensionPanelHook`, `AdminRouterSmokeTest::testSignedInAdminCanLoadEveryAdminGetPageWithoutErrors`, `OrderTest` |
| Customers: list filters (`has_account`) and one-time password reset link generation restricted to organization Admins (403 for Manager/Staff; 422 without online account) | `AdminBatch53Test::testCustomersListAndAdminOnlyPasswordResetLink`, `PasswordResetTest` |
| POS sales & `needs_review` queue: queue filtering/badge counts, detail view and required resolution note (422 when short; 403 for view-only) | `AdminBatch53Test::testPosSalesListNeedsReviewQueueAndResolve`, `AdminRouterSmokeTest::testSignedInAdminCanLoadEveryAdminGetPageWithoutErrors`, `PosTest` |
| Phase 1 repairs: a sent purchase order saves and shows its sent date (migration 0007 backfills older ones from the audit log) | `Phase1FixesTest::testSendingAPurchaseOrderSavesTheSentDate`, `Phase1FixesTest::testMigrationBackfillGivesAlreadySentOrdersTheirRealSentDate`, `AdminRouterSmokeTest` |
| Average cost is stored with four decimals and displayed rounded half up (₱124.67 for 124.6667) | `FormatTest::testPesoRoundsHalfUpInsteadOfCuttingOffExtraDecimals`, `Phase1FixesTest::testAverageCostIsStoredExactlyAndShownRoundedHalfUp` |
| Receive form offers batch code, expiry and bin only for variants that track batches; an expiry before today (Asia/Manila) is refused with a field error, today is accepted; over-receiving is refused for its quantities, not for empty optional fields | `Phase1FixesTest::testReceiveRefusesAnExpiryDateBeforeTodayButAcceptsTodayInManila`, `Phase1FixesTest::testReceiveStillRefusesAMalformedExpiryDateWithAFieldError`, `Phase1FixesTest::testReceivingMoreThanOrderedIsRefusedBecauseOfTheQuantitiesNotTheEmptyOptionalFields`, `Phase1FixesTest::testAPlainVariantIsReceivedWithoutAnyBatchFields`, `AdminRouterSmokeTest` |
| A partly paid order reads "Partly paid (₱X of ₱Y)" on the list and the order page while the stored status and the core rule are unchanged; the overpayment error uses ₱ | `FormatTest::testPaymentStatusReadsPartlyPaidOnlyBetweenZeroAndTheTotal`, `Phase1FixesTest::testPartialPaymentKeepsTheStoredStatusAndReadsPartlyPaid`, `Phase1FixesTest::testTheOverpaymentErrorUsesThePesoSign`, `AdminRouterSmokeTest` |
| Moving an order forward logs every step passed, in order, and stock is sold once on completion | `Phase1FixesTest::testMovingStraightToCompletedLogsEveryStepInOrderAndSellsStockOnce`, `Phase1FixesTest::testASingleStepMoveLogsOneEntryAndAJumpAheadLogsEachStepPassed` |
| Resolving a `needs_review` POS sale needs a real note and changes no stock | `Phase1FixesTest::testResolvingAReviewWithAnEmptyNoteIsRefusedAndTheSaleStaysInTheQueue`, `Phase1FixesTest::testResolvingAReviewDoesNotChangeStock` |
| Reports page: only people with `reports_admin:view` (Admin, Manager) open it; Cashier and Staff get 403, signed-out gets 401; the sidebar link follows the same rule | `AdminBatch54aTest::testTheCashierIsRefusedTheReportsPageAndSoIsStaff`, `AdminBatch54aTest::testTheSidebarShowsReportsOnlyToPeopleWhoMayOpenIt`, `AdminRouteSecurityTest` |
| Reports day boundaries are Asia/Manila: a sale at 23:30 belongs to that day and one at 00:30 to the next, in the day, month and year totals and in the default "today" | `AdminBatch54aTest::testADayBelongsToManilaTimeNotUtc`, `AdminBatch54aTest::testTheDefaultDayFollowsTheManilaClock` |
| Reports totals are exact, the breakdown rows add up to the total, and the totals equal the dashboard's (same views, same `period()`) | `AdminBatch54aTest::testDayMonthAndYearTotalsBreakdownsAndTheDashboardAllAgree` |
| Empty periods show zeros (every branch, day or month still listed); invalid day, month or year values give a field error (422) and never reach SQL | `AdminBatch54aTest::testAnEmptyPeriodShowsZerosNotErrors`, `AdminBatch54aTest::testInvalidDatesAreRefusedWithAFieldError`, `AdminBatch54aTest::testThePageShowsTheFiguresTheRuleTheChartAndTheFieldError` |
| `reports.tabs` extension tabs render (ids cleaned, the built-in Sales tab cannot be replaced, unlabelled tabs dropped); no tab strip without an extension | `AdminBatch54aTest::testAnExtensionTabRendersThroughTheReportsTabsHook`, `AdminBatch54aTest::testThePageHasNoTabsWhenNoExtensionAddsOne` |
| Every Reports view (day, month, year, and an invalid date) is requested through the real router; a controller missing from the `/{org}` route group's `use (...)` list fails here | `AdminRouterSmokeTest::testSignedInAdminCanLoadEveryAdminGetPageWithoutErrors` |
| Customers: Orders and Lifetime spent both leave out cancelled orders | `AdminBatch54aTest::testCustomersOrdersCountAndLifetimeSpentBothLeaveOutCancelledOrders` |
| Team (`/{org}/admin/team`): Manager, Staff and Cashier get 403 on every Team page and POST; signed-out visitors are redirected to sign-in; a missing or wrong CSRF token is refused and changes nothing | `AdminBatch54bTest::testManagerStaffAndCashierAreRefusedOnEveryTeamPageAndPost`, `testOnlyAnAdminHasReportsAdminEditSoOnlyAnAdminOpensTeam`, `testSignedOutVisitorsAreRedirectedToSignInAndSignedOutPostsChangeNothing`, `testEveryTeamWriteRefusesAMissingOrWrongCsrfTokenAndChangesNothing`, `testTheListServiceMethodsRefuseAnyoneWhoIsNotAnAdmin`, `AdminRouteSecurityTest` |
| Team: an Admin creates, edits, switches Staff and Cashier, deactivates and reactivates people in their own organization; no password is set or shown; nothing is deleted | `AdminBatch54bTest::testAnAdminCreatesAStaffAndACashierAccountInTheirOwnOrganization`, `testCreateValidatesTheFieldsAndRefusesADuplicateOnTheTeam`, `testAddingSomeoneWhoAlreadyHasAnAccountElsewhereChangesNothingAboutThatAccount`, `testAnAdminEditsNameEmailAndSwitchesBetweenStaffAndCashier`, `testEditRefusesBadValuesAndAnEmailAnotherAccountUsesAndKeepsTheOldData`, `testDeactivateAndReactivateWorkForStaffAndCashierAndNothingIsDeleted` |
| Team: a deactivated member cannot sign in and an open session stops working; deactivating someone who also works elsewhere only ends access here | `AdminBatch54bTest::testADeactivatedMemberCannotSignIn`, `testDeactivatingSomeoneWhoAlsoWorksElsewhereOnlyEndsAccessHere` |
| Team: tampered POSTs fail and change nothing: role set to admin, manager or a group role (create and edit; an edit is rolled back whole), another organization's user id, the actor's own id, an Admin or Manager target, a group-level account, a malformed id | `AdminBatch54bTest::testATamperedRoleIsRefusedOnCreateAndNothingIsCreated`, `testATamperedRoleIsRefusedOnEditAndTheWholeSaveIsRolledBack`, `testAUserFromAnotherOrganizationIsOutOfReachOnEveryTeamRoute`, `testTheActorsOwnAccountCannotBeChangedFromTheTeamPages`, `testAdminAndManagerTargetsCannotBeChanged`, `testAGroupLevelAccountIsNotOnTheTeamAndCannotBeReached`, `testAMalformedMemberIdIsNotFound` |
| Team reset link: shown once, not stored in plain text, not in the audit log or the application log, sent with no-cache headers, no password shown; a newer link retires the older one; the Reset links page still works | `AdminBatch54bTest::testAResetLinkIsShownOnceNeverStoredOrLoggedAndSentWithNoCacheHeaders`, `testANewResetLinkRetiresTheOldOneAndAPendingMemberCanGetOne`, `testTheExistingResetLinksPageStillWorksForAnAdmin`, `PasswordResetTest` |
| Team list: this organization only, Admin and Manager rows read-only with no actions, group-level accounts left out; search, sort, role and status filters and pagination with the `docs/api.md` parameters; unknown filters give a 422 field error | `AdminBatch54bTest::testTheListShowsOnlyThisOrganizationsTeamWithAdminAndManagerRowsReadOnly`, `testTheListSearchesSortsFiltersAndPaginatesWithTheSharedParameters`, `testTheListPageRefusesAnUnknownFilterOrSortWithAFieldError` |
| Reports polish: an empty period's Cost badge reads "No cost recorded" (with sales it still reads "Cost known for X% of sales"); a date that does not exist (2026-02-30) has its own message; the example date comes from today in Asia/Manila | `AdminBatch54bTest::testAnEmptyPeriodsCostBadgeSaysNoCostRecordedNotADash`, `testADateThatDoesNotExistGetsItsOwnMessageAndTheExampleComesFromTodayInManila`, `AdminBatch54aTest::testThePageShowsTheFiguresTheRuleTheChartAndTheFieldError` |
| Settings (`/{org}/admin/settings`): Manager, Staff, Cashier, a Super Admin and an Admin of another organization get 403 on every Settings page and POST; signed-out visitors are redirected to sign-in; a missing or wrong CSRF token is refused and changes nothing; a refused request writes no audit entry | `AdminBatch54c1Test::testManagerStaffCashierSuperAdminAndOutsiderAreRefusedOnEveryPageAndPost`, `testSignedOutVisitorsAreRedirectedToSignInAndSignedOutPostsChangeNothing`, `testEveryWriteRefusesAMissingOrWrongCsrfTokenAndChangesNothing`, `AdminRouteSecurityTest` |
| `BranchService` and `TerminalService` refuse a non-Admin actor on every method even when the controller is bypassed | `AdminBatch54c1Test::testTheServiceMethodsRefuseAnyoneWhoIsNotAnAdminEvenWhenTheControllerIsBypassed` |
| The hub lists every registered section with a description and a link; the sidebar Settings item opens it for an Admin and is not shown to a Manager | `AdminBatch54c1Test::testTheHubListsEveryRegisteredSectionWithADescriptionAndALink`, `testOnlyAnAdminOpensTheHubAndTheSidebarSettingsLinkOpensIt`, `AdminNavigationTest` |
| The hub, Branches (list, new, edit) and Terminals (list, new, edit) are requested through the real router; a controller missing from the `/{org}` route group's `use (...)` list fails here | `AdminRouterSmokeTest::testSignedInAdminCanLoadEveryAdminGetPageWithoutErrors` |
| Branches: create, edit and list (name, code, kind, flags, status, active terminals), output escaped, every validation message (code, name, address, city, province, region, kind), duplicate code, optional fields stored as null, no audit entry when nothing changed | `AdminBatch54c1Test::testAnAdminCreatesABranchAndItAppearsInTheListWithEscapedOutput`, `testTheListShowsNameCodeKindFlagsStatusAndTheNumberOfActiveTerminals`, `testBranchCreateValidatesEveryFieldWithItsOwnMessage`, `testADuplicateBranchCodeIsRefusedAndNothingIsAdded`, `testAnAdminEditsABranchAndTheCodeIsShownReadOnly`, `testBranchEditShowsEveryValidationMessageAndKeepsWhatWasTyped`, `testSavingABranchWithNoChangeWritesNoAuditEntry` |
| Tampered code, kind, status or branch id is refused or ignored and nothing is saved | `AdminBatch54c1Test::testATamperedCodeKindStatusOrBranchIdIsRefusedOrIgnoredAndNothingIsSaved`, `testATerminalCannotChangeBranchOrCodeAndLastSeenIsNeverEdited` |
| Delivery branch: the designation moves atomically and there is never more than one; a failed save leaves the old one in place; unticking is refused with a message; an inactive branch cannot be the delivery branch or a pickup point | `AdminBatch54c1Test::testMakingABranchTheDeliveryBranchMovesTheDesignationAtomically`, `testAFailedMoveLeavesTheOldDeliveryBranchInPlace`, `testUntickingTheCurrentDeliveryBranchIsRefusedWithAClearMessage`, `testAnInactiveBranchCannotBecomeTheDeliveryBranchOrAPickupPoint` |
| Branch deactivation is refused for the delivery branch, an active terminal, stock on hand, and the pickup or ship-from branch of an open order, each with its own message and test; a branch nothing uses deactivates and reactivates; nothing is deleted | `AdminBatch54c1Test::testDeactivationIsRefusedForTheDeliveryBranch`, `testDeactivationIsRefusedWhileTheBranchHasAnActiveTerminal`, `testDeactivationIsRefusedWhileTheBranchHoldsStockOnHand`, `testDeactivationIsRefusedForTheBranchOfAnOpenPickupOrder`, `testDeactivationIsRefusedForTheShipFromBranchOfAnOpenOrder`, `testEveryReasonIsListedWhenSeveralApply`, `testABranchNothingUsesDeactivatesAndReactivatesAndNothingIsDeleted`, `testReactivationIsAlwaysAllowedEvenIfTheBranchHasAnInactiveHistory` |
| The online pickup list still shows only active pickup points and ship-from still uses the active delivery branch | `AdminBatch54c1Test::testTheOnlinePickupListAndShipFromStillFollowTheBranchStatus`, `OrderTest` |
| Terminals: create, edit and list, every validation message, duplicate code, only active branches offered, branch and code fixed after create, an open POS shift blocks deactivation, an inactive branch blocks reactivation, nothing deleted | `AdminBatch54c1Test::testAnAdminCreatesEditsAndListsTerminals`, `testTerminalCreateValidatesEveryFieldAndRefusesADuplicateCode`, `testOnlyActiveBranchesAreOfferedAndAnInactiveBranchIsRefused`, `testATerminalCannotChangeBranchOrCodeAndLastSeenIsNeverEdited`, `testAnOpenPosShiftBlocksDeactivationUntilTheShiftIsClosed`, `testAnInactiveBranchBlocksReactivationOfItsTerminal`, `testATerminalDeactivatesAndReactivatesAndNothingIsDeleted` |
| Every Settings change writes an organization audit entry with the actor and no secret (no token, password or connection string) | `AdminBatch54c1Test::testEveryChangeWritesAnAuditEntryWithTheActorAndNoSecret` |
| Batch 5.4c-2 permissions: Manager, Staff, Cashier, a Super Admin and an Admin of another organization get 403 on every new page and POST; signed-out visitors are redirected; a missing or wrong CSRF token is refused and changes nothing; the three services refuse a non-Admin actor on every method even when the controller is bypassed | `AdminBatch54c2Test::testManagerStaffCashierSuperAdminAndOutsiderAreRefusedOnEveryNewPageAndPost`, `testSignedOutVisitorsAreRedirectedToSignInAndSignedOutPostsChangeNothing`, `testEveryWriteRefusesAMissingOrWrongCsrfTokenAndChangesNothing`, `testTheServiceMethodsRefuseAnyoneWhoIsNotAnAdminEvenWhenTheControllerIsBypassed` |
| The hub lists all five sections; the router smoke test requests every new GET page | `AdminBatch54c2Test::testTheHubListsAllFiveSectionsWithTheThreeNewOnesLinked`, `AdminBatch54c1Test::testTheHubListsEveryRegisteredSectionWithADescriptionAndALink`, `AdminRouterSmokeTest` |
| Discount rules: create (audited, escaped output), every field validated with boundaries, duplicate key, edit with a per-change audit, no audit when nothing changed, tampered key refused and tampered active flag ignored, deactivate and reactivate, unknown ids, no delete route | `AdminBatch54c2Test::testAnAdminCreatesADiscountRuleAndItIsAuditedAndListedWithEscapedOutput`, `testEveryDiscountFieldIsValidatedAndABadFormChangesNothing`, `testTheBoundariesOfEveryDiscountFieldAreAccepted`, `testADuplicateKeyIsRefusedEvenAgainstARuleThatAlreadyExists`, `testAnAdminEditsALabelPercentAndVatFlagAndEachChangeIsAudited`, `testSavingTheSameValuesWritesNothingAndAuditsNothing`, `testATamperedKeyIsRefusedAndATamperedActiveFlagIsIgnored`, `testDeactivateAndReactivateFlipTheFlagAreAuditedAndRefuseARepeat`, `testAnUnknownOrMalformedRuleIdIsNotFoundAndThereIsNoWayToDeleteARule` |
| Editing a discount rule changes future sales only: a recorded POS sale keeps its stored discount amounts after the percent and VAT flag are edited; a deactivated rule is not in the POS snapshot and cannot be applied | `AdminBatch54c2Test::testEditingARuleChangesFutureSalesOnlyAndARecordedSaleKeepsItsDiscountAmounts`, `testADeactivatedRuleIsNotOfferedToThePosAndIsOfferedAgainOnceReactivated` |
| Order steps: list in path order with order counts; the label always saves; each structural change is refused while an order is open and allowed when none is; an order on a terminal step or a cancelled order is not open | `AdminBatch54c2Test::testTheListShowsEveryStepInPathOrderWithItsConditionAndHowManyOrdersAreOnIt`, `testTheLabelCanAlwaysBeEditedEvenWhileOrdersAreOpen`, `testEveryStructuralChangeIsRefusedWhileAnOrderIsOpen`, `testAnOrderOnAFinishedStepOrACancelledOrderDoesNotCountAsOpen`, `testEveryStructuralChangeIsAllowedWhenNoOrderIsOpen` |
| Order steps: a step an order or history row references cannot be deleted even with no open order; each invariant (a completing last step, a step that applies always, terminal means complete, no order starts finished) is refused and rolled back with no audit entry | `AdminBatch54c2Test::testAStepThatAnOrderOrAHistoryEntryReferencesCannotBeDeletedEvenWithNoOpenOrder`, `testAChangeThatWouldLeaveNoStepThatCompletesAnOrderIsRefusedAndRolledBack`, `testAChangeThatWouldLeaveNoStepThatAppliesToEveryOrderIsRefusedAndRolledBack`, `testALastStepMustMapToCompleteBecauseStockIsOnlySoldOnACompleteStep`, `testNoOrderMayStartOnAFinishedStep` |
| Order steps: only the six conditions `OrderService` recognises and the three `maps_to` values are accepted; key shape, reserved key, read-only key, position range and uniqueness; unknown keys are 404; a new step joins the right order paths | `AdminBatch54c2Test::testAnApplyConditionOrMapsToTheOrderFlowDoesNotKnowIsRefused`, `testEveryConditionTheOrderFlowRecognisesIsAcceptedAndNothingElseEverApplies`, `testAStepKeyIsChosenOnCreateWithAStrictShapeAndCannotChangeAfterwards`, `testThePositionMustBeAWholeNumberFromOneToNineThousandNineHundredNinetyNineAndFree`, `testAnUnknownOrMalformedStepKeyIsNotFound`, `testANewStepJoinsThePathOfTheOrdersItAppliesTo` |
| Organization settings: core and extension settings are listed with label, type, value, default, range and the extension that adds them; a valid change saves as a typed value and is audited; only changed values are written; an out-of-range, non-numeric or unknown value is refused inline (422) and the whole save is rolled back; boolean, whole number and text keep their types | `AdminBatch54c2Test::testThePageListsEveryCoreSettingWithItsLabelTypeCurrentValueAndDefault`, `testExtensionSettingsAreListedWithTheirTypesLabelsRangesAndTheExtensionThatAddsThem`, `testAValidChangeIsSavedAsAWholeNumberAndAuditedAndOnlyChangedValuesAreWritten`, `testAnOutOfRangeOrNonNumericValueIsRefusedInlineAndNothingIsSavedNotEvenTheValidFields`, `testAnUnknownSettingKeyIsRefusedWith422AndNothingIsSaved`, `testABooleanAndAWholeNumberAndTextKeepTheirTypesForExtensionSettings`, `testExtensionSettingsKeepTheirOwnRangeAndTheyRefuseAnythingButOnOrOff`, `testSettingsAreDescribedForTheServiceWithExtensionMetadata` |
| Development seed (`php bin/seed.php --demo`) is repeatable with no duplicate rows | `AdminBatch51Test::testDevelopmentSeedIsCompleteAndIdempotent` |

## Stage 6 Batch 6.3a acceptance rules and the tests that check them (customer account API)

Back end only: `CustomerAccountService` and `/{org}/api/v1/account/...` (see "Account (customer)" in `docs/api.md`). Every request in
`CustomerAccountTest` goes through the real `App` + `Router` + `core/routes.php` + middleware stack with in-memory customer and staff sessions.

| Rule | Test |
| --- | --- |
| Every account endpoint is reachable through the real router; a controller missing from the `/{org}` route group's `use (...)` list answers 500 and fails here | `CustomerAccountTest::testEveryAccountEndpointIsReachableThroughTheRealRouterAndNeverAnswers500` |
| A signed-out request gets 401 on every endpoint and changes nothing; a signed-out write with no CSRF token is refused by CSRF first (403), as on every customer route | `CustomerAccountTest::testSignedOutRequestsGet401OnEveryEndpointAndChangeNothing`, `testASignedOutWriteWithoutATokenIsRefusedByCsrfFirstAsOnEveryCustomerRoute` |
| A staff session (even an Admin of the same organization) is not a customer session, and a staff CSRF token does not open the customer session | `CustomerAccountTest::testAStaffSessionIsNotACustomerSession` |
| A missing, empty, wrong or foreign CSRF token is refused on all six writes (403) and changes nothing, no audit entry, same session id, same password | `CustomerAccountTest::testEveryWriteRefusesAMissingOrWrongCsrfTokenAndChangesNothing`, `testTheCsrfTokenIsAlsoAcceptedAsAFormField` |
| The routes are exactly the eight documented ones, each on the tenant, the customer session (not staff) and `requireCustomer`, and each write carries CSRF | `AdminRouteSecurityTest::testTheAccountRoutesAreExactlyTheEightThatAreDocumented`, `testEveryAccountRouteNeedsTheTenantTheCustomerSessionAndASignedInCustomer`, `testEveryStateChangingAccountRouteRequiresTheCsrfToken`, `ApiAuthorizationTest::testEveryAccountRouteRunsBehindTheCustomerMiddleware`, `testEveryAccountEndpointTakesTheCustomerFromTheSessionAndNeverFromTheRequest`, `testOnlyTheKnownOpenEndpointsAreOpen` |
| Customer A cannot see or change customer B's profile; a customer id in the URL, query or body is ignored | `CustomerAccountTest::testTheProfileShowsOnlyTheSignedInCustomerWhateverIdIsSent`, `testCustomerAIsNeverShownOrChangedByCustomerBsRequestsEvenWithAIdInTheBody` |
| Customer A cannot update, delete or set the default of B's address: a plain 404, the same answer as an unknown or malformed id, also for a body that would fail validation; nothing changes and no audit entry is written | `CustomerAccountTest::testAnotherCustomersAddressIsAPlain404ForUpdateDeleteAndSetDefault`, `testAMalformedAddressIdIsTheSame404` |
| The repository filters every address query by the customer id on its own (the second guard behind the service's ownership check) | `CustomerAccountTest::testTheRepositoryItselfNeverTouchesAnotherCustomersAddress` |
| Profile update validates the name and phone with the registration messages, and never changes the email, status or password hash; an unchanged save writes no audit entry; the audit entry names fields, not values | `CustomerAccountTest::testProfileUpdateChangesNameAndPhoneAndNeverEmailStatusOrPassword`, `testProfileUpdateValidatesEveryFieldWithTheRegistrationMessages`, `testProfileBoundariesAndClearingThePhone`, `testProfileUpdateAuditNamesTheFieldsAndNeverTheValues`, `testMalformedJsonIsABadRequestAndAFormBodyWorksToo` |
| Address validation: each field has its own message; label 40, line 1 200, barangay, city and province 100; postal code exactly 4 digits as a string; text tidied; nothing saved on error | `CustomerAccountTest::testAddressValidationGivesEachFieldItsOwnMessage`, `testAddressBoundariesAreAcceptedAndTextIsTidied`, `testUpdatingAnAddressReplacesTheFieldsAndClearsLeftOutOptionalOnes` |
| The first address becomes the default and no input changes that; exactly one default after create, set default, edit and delete; deleting the default promotes the newest remaining address; the list is default first, then newest | `CustomerAccountTest::testTheFirstAddressBecomesTheDefaultAndNoInputCanChangeThat`, `testExactlyOneDefaultAfterEveryOperation`, `testDeletingTheDefaultPromotesTheNewestRemainingAddressNotTheOldest`, `testTheListShowsTheDefaultFirstThenTheNewest` |
| At most 10 addresses per customer (409 on the eleventh, nothing saved, per customer, a deleted slot can be reused) | `CustomerAccountTest::testNoMoreThanTenAddressesPerCustomer` |
| Every address change writes an audit entry with the customer id and no address text | `CustomerAccountTest::testEveryAddressChangeWritesAnAuditEntryWithNoAddressTextInIt` |
| A wrong current password is a 422 on `current_password`, recorded under the `customer` scope, changes nothing and leaves the attempted password out of the audit log | `CustomerAccountTest::testAWrongCurrentPasswordIsA422OnThatFieldIsRecordedAndChangesNothing` |
| The lockout is the sign-in lockout: after `LOGIN_MAX_ATTEMPTS` wrong current passwords even the right one gets 429 with the sign-in message and `Retry-After`, sign-in is locked too, failed sign-ins count here, a correct password clears earlier failures, a blank field is not counted | `CustomerAccountTest::testWrongCurrentPasswordsLockTheCustomerOutAtTheSameLimitAsSignIn`, `testFailedSignInsCountTowardsThePasswordChangeLockoutToo`, `testACorrectPasswordClearsEarlierFailuresLikeSignInDoes`, `testABlankCurrentPasswordIsAFormErrorNotAGuess` |
| A weak password, a password equal to the email (any case), a too long one, only spaces and a mismatched or missing confirmation are refused (422 on `new_password` or `new_password_confirmation`) and nothing changes | `CustomerAccountTest::testWeakEmailAndMismatchedNewPasswordsAreRefusedAndNothingChanges` |
| Success stores a real `password_hash` (not the plain text), the old password stops working and the new one works, the session id changes and the customer stays signed in | `CustomerAccountTest::testChangingThePasswordStoresARealHashEndsTheOldPasswordAndRegeneratesTheSession` |
| `customer.password_changed` is audited and no audit row about the customer holds a password, a hash or a token | `CustomerAccountTest::testThePasswordChangeAuditEntryExistsAndHoldsNoPasswordHashOrToken` |
| Other devices stay signed in (PHP sessions), as `docs/api.md` says | `CustomerAccountTest::testOtherDevicesStaySignedInBecauseSessionsArePhpSessions` |
| Unsupported methods answer 405 and reach no service | `CustomerAccountTest::testUnsupportedMethodsAnswer405AndNeverReachAService` |

`CsrfTest` is a unit test of the middleware and the token, and it lists no routes, so it is not extended; the route lists are checked in `AdminRouteSecurityTest`
(real routes) and the per-write CSRF behaviour in `CustomerAccountTest`. `AdminRouterSmokeTest` loads Admin pages with a staff session and is not extended.

To run the PHPUnit 9 setup used in the sandbox (PHP 8.3, PostgreSQL 16): use a copy of `phpunit.xml.dist` without the PHPUnit 11 schema line and run
`phpunit -c <copy> --filter CustomerAccountTest`. The repository's own `phpunit.xml.dist` is for PHPUnit 11.

To reset the demo organization's data, follow `docs/reset-demo.md`.

## Stage 6 acceptance rules and the tests that check them

**Batch 6.1, Online Shop shell and browsing** (`tests/Database/ShopRouterSmokeTest.php`, `tests/Database/ShopBrowseTest.php`, base class `tests/Support/ShopTestCase.php`). The Database tests need the two `_test` databases, as before.

| Rule | Test |
| --- | --- |
| Every Shop GET page (home, listing with each filter, sort and a battery of bad values, product detail with and without `?variant=`, the 404) answers 200 (or the intended 404) as a guest and as a signed-in customer, with no PHP warning and no error text. The demo organization has no product photos, so these pages all render the inline placeholder. | `ShopRouterSmokeTest::testEveryShopGetPageLoadsForAGuestAndForASignedInCustomer` |
| Pages work with an empty catalog; an unknown organization or Shop path is a 404, not a 500. | `ShopRouterSmokeTest` (other two tests) |
| Listing: brand, category (a top-level category includes its children), price range, text, number and yes/no attributes, combined filters; drafts never show. | `ShopBrowseTest::testListingFiltersByBrandCategoryPriceAndAttributes` |
| Sorting by name, price and newest, both directions, with the chosen sort selected in the box. | `testSortOrders` |
| Search by name or SKU, the result count, the removable search chip, the text kept in the header box. | `testSearchFindsProductsShowsTheCountAndKeepsTheTextInTheBox` |
| Result count, one removable chip per filter (the link drops only that filter), clear all, the empty state. | `testResultCountChipsAndTheEmptyState` |
| Pagination keeps the whole state in every link; a page past the end shows the last page; a bad page number is ignored with a notice. | `testPaginationUsesTheSharedQueryParameters` |
| Unknown or malformed filter values (wrong shape, nested arrays, huge numbers, bad keys) are ignored with a notice or shown as a field error, never a 500. | `testUnknownAndMalformedFilterValuesAreIgnoredOrShownAsFieldErrorsNeverAServerError` |
| Filter options show counts, and choosing a brand or category does not shrink its own list. | `testFilterOptionsShowCountsAndStayWideWhenOneIsChosen` |
| Detail: the default variant is rendered by the server, every variant's data is in data attributes, `?variant=` renders another variant, the quantity box follows the variant's step and minimum, the VAT note appears once, Add to cart is disabled with its note, description, attribute table, breadcrumb. | `testDetailRendersTheDefaultVariantAndTheDataOfEveryVariant` |
| An unknown, draft, discontinued or no-active-variant product is the Shop's 404 page. | `testAnUnknownOrInactiveSlugIsA404Page` |
| A product with no photo shows the inline placeholder; photos are linked with size, lazy loading and the primary first; thumbnails link to every photo. | `testProductsWithoutPhotosShowThePlaceholderAndPhotosAreLinkedSafely` |
| Tier prices appear only for a signed-in customer who qualifies (quantity tiers for any signed-in customer, tier and type tiers only on a match), never for a guest. | `testTierPricesAppearOnlyForASignedInCustomerWhoQualifies` |
| No cost, trade price, reorder level or exact stock figure appears in any page. | `testNoCostTradePriceOrExactStockFigureAppearsInAnyPage` |
| HTML in a product, brand, category, variant, attribute or search text is escaped on every page. | `testHtmlInProductDataIsEscapedOnEveryPage` |
| No page contains a URL to another host. | `testNoPageContainsAUrlToAnotherHost` (and the existing `NoExternalHostsTest` for the templates and assets) |
| Alt text and image sizes, a label for every field, the skip link, one h1 and no skipped heading level, on six kinds of page. | `testAltTextLabelsSkipLinkAndHeadingOrder` |
| Home: neutral line or the organization's own `shop_tagline` (plain text), top-level category tiles, newest first. | `testHomeShowsCategoriesNewestProductsAndTheOrganizationsOwnLine` |
| `orgs/{slug}/shop/home.php` replaces the built-in home page (a temporary organization folder, removed afterwards). | `testAnOrganizationCanReplaceTheShopHomePage` |
| `navigation.shop` and `product.detail.sections` items are cleaned, extensions receive only public fields, section titles are escaped and bodies printed as written. | `testNavigationHookItemsAreCleanedAndTheShopLinkIsFirst`, `testProductSectionsHookIsCleanedGetsOnlyPublicFieldsAndIsPrintedByTheTemplate` |

`TemplateShellTest` and `AppViewTest` now copy the Shop partials into their temporary template trees, because the Shop layout is built from several partials.

## Manual checks in the browser (Stage 2)

With the database set up as in `database/roles/README.md` and the demo organization migrated:

```powershell
php bin/create-user.php --email=admin@example.test --name="Demo Admin" --org=demo --role=admin --generate-password
php bin/create-user.php --email=cashier@example.test --name="Demo Cashier" --org=demo --role=cashier
php -S localhost:8000 -t public
```

1. Open http://localhost:8000/demo/admin/login and sign in with the generated password. A wrong password and a wrong email show the same message.
2. On the page you land on, choose "Generate a password reset link", pick "Staff or cashier", enter `cashier@example.test`.
3. Open the link shown, choose a password, then sign in as the cashier. The cashier sees no reset link option.
4. A link works once: opening it again and submitting shows "invalid or has expired".

Customer endpoints (PowerShell keeps the session cookie in `$s`):

```powershell
$base = "http://localhost:8000/demo/api/v1/auth/customer"
$r = Invoke-RestMethod "$base/csrf" -SessionVariable s
$headers = @{ "X-CSRF-Token" = $r.data.csrf_token }
$body = @{ full_name = "Ana Reyes"; email = "ana@example.test"; password = "a-long-password-1" } | ConvertTo-Json
Invoke-RestMethod -Method Post "$base/register" -WebSession $s -Headers $headers -ContentType "application/json" -Body $body
Invoke-RestMethod "$base/me" -WebSession $s
```

## Browser hand-check, Batch 5.4b Team and Reports polish

Sign in as the demo Admin, then:

1. The sidebar shows **Team** and **Settings** (Manage group). Sign in as a Manager: Reports is shown, Team and Settings are not. Typing `/demo/admin/team` as a Manager gives the 403 page.
2. **Team** lists everyone on the team. Admin and Manager rows say "Read-only" and have no link. Try the search box, the Role and Status filters, the column headings (sort) and Previous/Next with 10 rows per page.
3. **Add team member**: add a Cashier. You land on their page with a notice, their status is Pending, and no password was asked for.
4. On that page choose **Generate password reset link**. The link appears once. Open it in a private window, set a password, sign in as that person. Press Back and reload the reset page: the link must not reappear from the browser cache.
5. Change the Cashier's role to Staff and the name, press **Save changes**. Try an email that another person uses: the form shows the error and keeps what you typed.
6. **Deactivate** the person. Their status reads Inactive; in a private window they cannot sign in. **Reactivate** brings them back.
7. Open your own row from the address bar (`/demo/admin/team/{your id}`): it is read-only with no buttons.
8. **Reports**, Month view: the Month box looks like the Day and Year boxes (same height, border and font). At 1280 and 1920 pixels wide the Cost card badge stays inside the card and the page has no sideways scrollbar. Pick a year with no sales: the Cost card says "No cost recorded". Enter 2026-02-30 as a Day: the message says the date does not exist; enter `16/11/2026`: the message asks for YYYY-MM-DD with an example from today's date.

## Browser hand-check, Batch 5.4c-1 Settings (Branches and Terminals)

Sign in as the demo Admin (the demo seed has three branches and two terminals), then:

1. The sidebar shows **Settings** (Manage group). Click it: the hub shows a **Branches** card and a **Terminals** card, each with a description and an Open button. Sign in as a Manager: the Settings link is not shown, and typing `/demo/admin/settings` gives the 403 page. Check Staff and Cashier the same way.
2. **Branches** lists every branch with name, code, kind, flags (Pickup point, Delivery branch), status and active terminals. Click a name, then **Back to branches**.
3. **Add branch**: leave everything empty and press Add branch; each field shows its own message and keeps what you typed. Enter the code `bcd-main` in lower case: it is refused; enter a code that already exists: it is refused. Add a branch with the code `TEST-1`, kind Store, Pickup point ticked.
4. Open `TEST-1`. The Code box is greyed out and cannot be typed in. Change the name and city, press **Save changes**, and see the notice and the new values.
5. Tick **Delivery branch** on `TEST-1` and save. Open the list: only `TEST-1` has the Delivery branch flag. Now untick it on `TEST-1` and save: the page explains that you tick it on another branch instead and nothing changes.
6. Press **Deactivate** on the delivery branch: the message says it is the delivery branch. Move the delivery flag to another branch, then try to deactivate a branch that has an active terminal, one that holds stock (see Inventory), and one that is the pickup or ship-from branch of an open order (see Orders): each shows its own reason and the status stays Active. Deactivate `TEST-1` (nothing uses it): its status reads Inactive, and check `GET /demo/api/v1/checkout/options` (signed in or not): `TEST-1` is no longer in `pickup_branches`. **Reactivate** it.
7. Deactivate `TEST-1` again, open it, tick **Pickup point** while it is inactive and save: the page says to reactivate it first. Reactivate it.
8. **Terminals** lists code, name, branch, status and last seen (Never until the POS has been used). **Add terminal**: the Branch box offers only active branches (deactivate `TEST-1` first to check it disappears). Add terminal `T9` at an active branch. Try `t9`, a 7 character code and an existing code: each is refused with its own message.
9. Open `T9`: the Code and Branch boxes are greyed out, only the Name can change. Deactivate it, then deactivate its branch (it has no other active terminal and nothing else uses it), then try to reactivate `T9`: the page says its branch is inactive. Reactivate the branch first, then the terminal.
10. Open a POS shift on a terminal in the POS app (or use the seed's open shift) and press **Deactivate** on that terminal in Settings: the page says it has an open shift. Close the shift and try again.
11. Try the address bar: `/demo/admin/settings/branches/not-a-valid-id` gives the 404 page. There is no Delete button anywhere.
12. At 1280 and 1920 pixels wide the tables and forms fit with no sideways scrollbar, and every field can be reached and used with the keyboard alone.

## Browser hand-check, Batch 5.4c-2 Settings (Discount rules, Order steps, Organization settings)

First rerun `database/roles/04_grant_org.sql` on the organization database (it now lets the web role delete an unused order step). Then sign in as the demo Admin:

1. The Settings hub shows five cards: Branches, Terminals, **Discount rules**, **Order steps**, **Organization settings**. As a Manager, Staff and Cashier each new address gives the 403 page.
2. **Discount rules** lists the seeded rules (name, key, percent, VAT, status, sales). **Add discount rule**: submit empty (each field shows its message and keeps what you typed); try the key `Promo`, `1promo`, a 41 character key, and an existing key; try percent `101`, `-1`, `12.345`, `abc`. Add `promo10`, 10 percent. Open it: the Key box is greyed out. Change the percent to `12.5` and save.
3. In the POS app (or after a sync) sell something with a rule, then in Settings change that rule's percent: open the earlier sale under POS sales and check its discount and total did not change (its discount name follows a renamed rule). A new sale uses the new percent.
4. **Deactivate** `promo10`: the status reads Inactive, the POS no longer lists it after its next sync, and deactivating again shows a message. **Reactivate** it. There is no Delete button.
5. **Order steps** lists the steps in order with name, key, counts as, last step, applies when and orders. Rename a step and save: it works even with open orders (check Orders for one that is not completed or cancelled).
6. With an open order, try **Add step**, change a position, the Counts as box, the Last step switch, the Applies when box and **Delete step**: each is refused with the message that orders are open, and nothing changes. Finish or cancel every open order (or use a fresh demo database) and repeat: they work. After that, put things back.
7. On an empty-of-orders organization: make Completed no longer the last step, and change its Counts as to In progress, and delete it: each is refused (a step must map to Complete and be the last step). Make Placed apply to pickup only while no other step applies always: refused. Make Ready the last step: refused (a last step must map to Complete). Add a last step at position 5: refused (orders would be born finished). After each refusal the list is unchanged.
8. Try to delete a step that orders or history still use: refused with the count. The key box on an existing step is greyed out. `/demo/admin/settings/order-steps/Not-A-Key` gives the 404 page.
9. **Organization settings** lists the deposit percentage, reservation time and near-expiry warning with label, value, default and allowed range (and, for an organization with extensions, an Added by extensions card naming each extension). Change the deposit to `30` and save: the notice shows and the value stays. Enter `101` in one box and a valid number in another and save: the message shows under the bad box and neither is saved. Switch an extension on/off setting and save; reload and check it stayed.
10. At 1280 and 1920 pixels wide the tables and forms fit with no sideways scrollbar, and everything can be reached and used with the keyboard alone (including the switch).

## Hand-check, Batch 6.3a customer account API

Back end only, so check it with a REST client. PowerShell, with the demo organization migrated and `php -S localhost:8000 -t public` running. Two customers are used, `$s`/`$h` and `$s2`/`$h2`.
The function prints the status and body of failures as well as successes.

```powershell
$base = "http://localhost:8000/demo/api/v1"; function Call($sess, $hdr, $m, $p, $b) { try { Invoke-RestMethod -Method $m "$base$p" -WebSession $sess -Headers $hdr -ContentType "application/json" -Body ($b | ConvertTo-Json) | ConvertTo-Json -Depth 6 } catch { "$($_.Exception.Response.StatusCode.value__) $($_.ErrorDetails.Message)" } }
```

1. **Sign in two customers.** Register `ana-check@example.test` into `$s` and `ben-check@example.test` into `$s2`, then read each session's CSRF token (registering rotates it, so ask again):

   ```powershell
   $r = Invoke-RestMethod "$base/auth/customer/csrf" -SessionVariable s; $h = @{ "X-CSRF-Token" = $r.data.csrf_token }; Call $s $h POST /auth/customer/register @{ full_name = "Ana Check"; email = "ana-check@example.test"; password = "a-long-password-1" }; $h = @{ "X-CSRF-Token" = (Invoke-RestMethod "$base/auth/customer/csrf" -WebSession $s).data.csrf_token }
   $r2 = Invoke-RestMethod "$base/auth/customer/csrf" -SessionVariable s2; $h2 = @{ "X-CSRF-Token" = $r2.data.csrf_token }; Call $s2 $h2 POST /auth/customer/register @{ full_name = "Ben Check"; email = "ben-check@example.test"; password = "a-long-password-2" }; $h2 = @{ "X-CSRF-Token" = (Invoke-RestMethod "$base/auth/customer/csrf" -WebSession $s2).data.csrf_token }
   ```

2. **Signed out gives 401.** `$none = New-Object Microsoft.PowerShell.Commands.WebRequestSession; $nr = Invoke-RestMethod "$base/auth/customer/csrf" -WebSession $none; $hn = @{ "X-CSRF-Token" = $nr.data.csrf_token }; Call $none $hn GET /account/profile; Call $none $hn POST /account/addresses @{ line1 = "1 Road"; city = "Silay"; province = "Negros Occidental" }` both print `401`. With no `X-CSRF-Token` at all, a write prints `403` (CSRF is checked first).
3. **Profile.** `Call $s $h GET /account/profile` shows Ana's id, name, email and phone and no password. `Call $s $h PUT /account/profile @{ full_name = "Ana M. Check"; phone = "0917 123 4567"; email = "other@example.test"; status = "inactive" }`: the name and phone change, the email stays `ana-check@example.test`. `... @{ full_name = "A"; phone = "abc" }` prints `422` with a message for each field.
4. **Addresses.** Add three: `Call $s $h POST /account/addresses @{ label = "Home"; line1 = "12 Rizal Street"; city = "Bacolod City"; province = "Negros Occidental"; postal_code = "6100" }` (repeat with labels `Work` and `Parents`). The first has `is_default: true`, the others false, even if you add `is_default = $true`. `postal_code = "61"` and a `label` of 41 characters each print `422`. `Call $s $h GET /account/addresses` lists the default first, then the newest.
5. **Set the default.** Copy the id of `Parents` into `$p`, then `Call $s $h POST /account/addresses/$p/default`. The list now shows only `Parents` as the default and it is first. Editing another address (`PUT /account/addresses/{id}` with all fields) never moves the default.
6. **Delete the default.** `Call $s $h DELETE /account/addresses/$p`: the most recently created address that is left (`Work`) becomes the default. Delete the rest: the list is empty, and a new address is the default again.
7. **The limit.** Add 10 addresses; the 11th prints `409` and the list still has 10. Delete one and the next add works.
8. **Another customer's address.** Add an address as Ben (`$s2`) and copy its id into `$b`. As Ana run `Call $s $h PUT /account/addresses/$b @{ line1 = "x"; city = "x"; province = "x" }`, `Call $s $h POST /account/addresses/$b/default` and `Call $s $h DELETE /account/addresses/$b`: all print `404` with the same message as `DELETE /account/addresses/3f0c8a52-6b7e-4a55-9d0e-1c2b3a4d5e6f`. As Ben the address is unchanged.
9. **CSRF.** `Call $s @{} PUT /account/profile @{ full_name = "Nope Nope" }` and the same with `@{ "X-CSRF-Token" = "wrong" }` print `403` and the name does not change.
10. **Password.** `Call $s $h POST /account/password @{ current_password = "wrong-password-1"; new_password = "a-new-passphrase-7"; new_password_confirmation = "a-new-passphrase-7" }` prints `422` on `current_password`. Weak (`short`), the email address, and a different confirmation each print `422` on their own field. With the right current password it prints `password_changed: true`.
11. **Old and new password.** Sign in on a new session with the old password (`POST /auth/customer/login`): it prints `401`. The new password signs in. Your first session is still signed in (`Call $s $h GET /account/profile`), and so would a session on another device be: that is expected.
12. **Lockout.** Send wrong current passwords until the limit (`LOGIN_MAX_ATTEMPTS`, 5 by default): the next request, even with the right password, prints `429` ("Too many sign-in attempts") and sign-in is locked too. Wait `LOGIN_LOCKOUT_MINUTES` before testing again.
13. **Audit.** In the core database, `customer.profile_updated`, `customer.address_*`, `customer.password_changed` and `customer.password_change_failed` rows exist in `audit_log`, and none of their `detail` values contains a password, a hash, a token or an address.

## Browser hand-check, Batch 6.1 Online Shop shell and browsing

No browser was used to build Batch 6.1: the PHP was tested through the router, and the JavaScript modules were exercised in a simulated DOM (jsdom), which is not a browser. Layout, spacing and every visual rule below are unchecked until you do this. Run `php bin/publish-assets.php` if you changed an asset, start the site, and open `/demo/shop`. Do every step at **360 px** and at **1280 px** wide (browser developer tools, device toolbar), then repeat the keyboard steps with the mouse set aside.

1. **No sideways scroll.** At 360 px, scroll the home page, the listing, a product page and the 404 page (`/demo/shop/products/nope`): the page never scrolls sideways, no text runs off the edge, and long product names wrap.
2. **Header.** At 1280 px: brand, Shop link, search box on one row, no menu button. Below 720 px: brand and a **Menu** button; the button opens the Shop link, and Escape or a click outside closes it. No empty gap where Cart and Sign in will go (they are empty slots in this batch).
3. **Home.** The hero shows the organization name and a line (neutral text unless the organization has a `shop_tagline` setting); category tiles are two across at 360 px and four across at 1280 px; New arrivals shows the newest products; with no photos every card shows the soft placeholder box with a small outline mark, not a broken image.
4. **Listing at 1280 px.** Filters on the left (Category tree with counts, Brand, Price, attributes), results on the right, sort box above. Choose a category, a brand and a sort: the page reloads each time (the address changes and carries the state). Type a price range and press Enter or **Apply filters**: it does not reload while you tab between the two boxes. Chips appear for each filter; clicking one removes only that filter; **Clear all filters** removes them all. Copy the address into a new tab: the same list appears.
5. **Listing at 360 px.** Filters are behind a **Filters** button. It opens a panel from the left with a dark backdrop; Tab stays inside it; Escape, **Close** and the backdrop close it and put the focus back on the Filters button. The page behind does not scroll while it is open.
6. **Without JavaScript** (developer tools, disable JavaScript, reload): the filters sit above the results, **Apply** appears next to the sort box, the product page shows every photo stacked, **Show this option** appears under the variants, and the menu links are visible without the button.
7. **Bad addresses.** Try `/demo/shop/products?category_id=abc`, `?min_price=abc`, `?sort=bogus`, `?page=0`, `?page=9999`, `?brand_id[]=x`: each gives a normal page (a notice or a red message under the price box), never an error page.
8. **Search.** Search for part of a product name in the header: the result page says Search results, shows a chip, and keeps your text in the box. Search for text that matches nothing: the empty state offers **Show all products**.
9. **Product page.** Price, "Prices include VAT." (once), SKU, availability (a word only: In stock or Out of stock, never a number), the Details table and the description. Pick another variant: the price, SKU, availability and quantity step change at once without a reload, and the address gains `?variant=`; reload keeps the choice. The quantity box accepts steps of 0.5 for a weight variant. **Add to cart** is greyed out and the note says the cart opens soon.
10. **Photos** (upload two or three in Admin first): the primary photo is first; thumbnails below; clicking or pressing Enter on one shows that photo; with a thumbnail focused the Left, Right, Home and End keys move between them. With JavaScript off, all photos are visible one under the other.
11. **Signed-in prices.** The customer sign-in page arrives in Batch 6.2, so the signed-in view cannot be reached in a browser yet; it is covered only by the automated test (`testTierPricesAppearOnlyForASignedInCustomerWhoQualifies`). As a guest, check that no **Your prices** table ever appears on a product page.
12. **Keyboard only.** From the top of any page, Tab reaches **Skip to the main content** first and it works; then the header, search, filters, cards and pagination in a sensible order; every link, button, checkbox, radio and select shows a clear focus ring; nothing needs a mouse; no focus trap except the open filter drawer.
13. **Look.** Headings are in Source Serif 4, everything else in Inter; no font or script is fetched from another host (developer tools, Network tab: only your own host). If the organization has a `primary` branding color set, buttons, links, chips and the selected variant use it; nothing stays the default teal.
14. **Touch targets.** At 360 px every link and button you would press with a thumb is at least 48 px high (nav links, chips, pagination, filter choices, breadcrumb links, the Filters button).

## Stage 6 Batch 6.2 acceptance rules and the tests that check them (cart, sign-in, checkout, orders, receipt)

PHP tests are in `tests/Database/ShopAccountFlowTest.php` (through the real router, middleware and services, with in-memory sessions), `tests/Unit/ShopRedirectTest.php` (the `next` table), and `testEveryShopCustomerPageLoadsAsAGuestAndAsASignedInCustomer` in `ShopRouterSmokeTest`. Data providers use PHPUnit attributes (`#[DataProvider]`), so run the suite with PHPUnit 10 or newer (see the note under the counts in `AGENTS.md`).

| Rule | Test |
| --- | --- |
| Sign-in signs in, changes the session id and goes to `next` or the Shop home. | `testSignInSignsTheCustomerInChangesTheSessionIdAndGoesToNextOrTheShop` |
| A wrong password and an unknown email give the same message; the email is kept, the password never is. | `testAWrongPasswordAndAnUnknownEmailGiveTheSameMessage` |
| Too many wrong passwords lock sign-in with the existing limit (429, `Retry-After`), even for the right password. | `testTooManyWrongPasswordsLockSignInWithTheExistingLimit` |
| Sign-in and sign-out without a CSRF token are refused (403) and change nothing; sign-out clears the session and is never a link. | `testSignInWithoutACsrfTokenIsRefusedAndSignsNobodyIn`, `testSignOutNeedsCsrfAndClearsTheSession` |
| Registration shows inline errors tied to their fields, keeps what was typed, creates and links the account and signs the customer in. | `testRegistrationShowsInlineErrorsAndKeepsWhatWasTyped`, `testRegistrationCreatesTheAccountAndSignsTheCustomerIn` |
| A duplicate email keeps the documented 409 wording and reveals nothing else. | `testRegisteringAnExistingEmailKeepsTheDocumentedBehaviourAndRevealsOnlyThat` |
| `next` is accepted only for a path inside this Shop; absolute, protocol-relative, backslash, encoded, dot-segment, newline, fragment, Admin, other-organization and loop-back (sign-in, register) values are ignored. | `ShopRedirectTest::testOnlyAPathInsideThisShopIsAccepted` (43 cases), `testOnlyAShopPathIsAcceptedAsNextAfterSignIn` (23 cases through the router), `testNextIsAlsoCheckedOnRegistrationAndCannotBeAnArray` |
| A guest on checkout, the order list, an order or a receipt is sent to sign-in with `next` (query kept); the cart page is open to guests. | `testGuestsAreSentToSignInWithNextOnEveryCustomerPage`, `testTheCartPageIsOpenToGuestsAndSignInKeepsItsNext` |
| Every customer page sends `Cache-Control: no-store`. | `testEveryCustomerPageSendsNoStore` |
| A customer sees only their own orders; another customer's order or receipt, an unknown id and a malformed id are the same 404 page. | `testACustomerSeesOnlyTheirOwnOrdersAndAnotherCustomersOrderIsTheSame404AsAnUnknownOne` |
| The order list filters by status, pages, shows an empty state and survives a hand-edited address. | `testTheOrderListFiltersByStatusAndPagesAndShowsAnEmptyState` |
| The order page shows totals with VAT, fulfilment, payment and the timeline, has no cancel control, and shows the placed notice only after checkout. | `testTheOrderPageShowsTotalsFulfilmentPaymentAndTheTimelineWithoutCancelControls` |
| The receipt shows the VAT breakdown, payments and balance, hides staff-entered references, has no legal wording and a Print button. | `testTheReceiptShowsTheVatBreakdownPaymentsAndTheBalanceAndIsPrintReady` |
| `orgs/{slug}/shop/order-receipt.php` replaces the receipt (a temporary organization folder, removed afterwards). | `testAnOrganizationCanReplaceTheReceiptFromItsOwnFolder` |
| No cost, no other host, and escaped product, customer, branch and address text on every new page. | `testNoCustomerPageShowsACostOrAnotherHostAndEveryUserTextIsEscaped` |
| After a customer reset the reset page offers the Shop sign-in (never the Admin); staff keep the Admin link. | `testTheResetPageOffersTheShopSignInAfterACustomerResetAndKeepsStaffBehaviour` |
| The header shows Cart, Sign in and Register for a guest, and Cart, My orders and a CSRF-protected Sign out for a customer. | `testTheHeaderShowsTheRightLinksForAGuestAndForASignedInCustomer` |
| The price answer carries each line's quantity rule and flags each bad line as `items.{variant_id}` while the old keys stay. | `testThePriceAnswerCarriesTheQuantityRuleAndFlagsEachBadLineByItsVariantId` |
| The whole purchase: register, price, check out for pickup and for delivery, totals, reservations at the right branch, a stock shortage creating nothing, both orders on the customer's pages and in the Admin list. A signed-out checkout call is refused. | `testTheWholePurchaseFromRegistrationToTheAdminOrderList`, `testASignedOutCheckoutCallIsRefusedAndCreatesNothing` |
| Every new GET page loads as a guest (redirect or 200) and as a signed-in customer, with no error text. | `ShopRouterSmokeTest::testEveryShopCustomerPageLoadsAsAGuestAndAsASignedInCustomer` |

Node (`node --test`, files `tests/js/shop-*.test.js`): `shop-cart.test.js` (add, merge, remove, step and minimum from the data given, decimals, the 50-line limit, corrupt, wrong-version or oversized storage, and that only variant ids and quantities are ever stored), `shop-api.test.js` (the envelope, a 422 mapped to field errors, a network failure, a non-JSON answer, `Retry-After`, a stale CSRF token refreshed once), `shop-checkout-model.test.js` (request bodies, the saved-address prefill, error mapping, the stock shortage in plain words, money, dates and quantities). The Shop modules that touch the DOM (`cart-page.js`, `checkout.js`, `add-to-cart.js`, `cart-badge.js`) have no automated test; the hand-check below covers them.

Break-it proofs run for 6.2 (each failed the named test, the file was restored from a copy with its hash confirmed, and the suites were rerun): CSRF removed from the Shop sign-in POST fails `testSignInWithoutACsrfTokenIsRefusedAndSignsNobodyIn`; the session check removed from the checkout page fails `testGuestsAreSentToSignInWithNextOnEveryCustomerPage`; the ownership check removed from the order lookup fails the other-customer test; the `next` validation removed fails 56 cases; the new controllers removed from the route group's `use` list fails the smoke test with HTTP 500; `cart.js` storing a unit price fails two Node tests.

## Browser hand-check, Batch 6.2 Online Shop cart, sign-in, checkout, orders and receipt

No browser was used to build Batch 6.2. The PHP pages were tested through the router; the pure JavaScript was tested in Node. Layout, touch use, focus, screen-reader announcements, printing and the live cart are unverified until you do this. Use the `demo` organization with a few products in stock at a pickup branch and a delivery origin branch. Do the narrow checks at 360 px (browser device mode).

1. **Add to cart and the badge.** Open a product page signed out. Add 2: a polite "Added to cart. View cart" line appears and the header badge shows 1. Add the same variant again: the badge stays 1 and the cart page later shows quantity 4. Pick a variant that sells by the half (or has a minimum above 1) and try a quantity that breaks its step or minimum: the line explains why and nothing is added. Open the shop in a second tab and add something: the first tab's badge updates without a reload.
2. **A tampered cart.** On the cart page open DevTools, Application, Local Storage, the key `gfh-cart:demo`. Edit the value by hand: add `"unit_price":"1.00"` to a line, then put in a variant id that does not exist, then a quantity of `0.3` on a whole-number product. Reload each time. The prices shown are always the server's (a fake price is ignored and dropped on the next change); an unknown variant or a bad quantity is flagged in words with a Remove button and Continue to checkout stays off; text that is not valid JSON gives an empty cart.
3. **Register, sign in, return to checkout.** Signed out, put an item in the cart and press Continue to checkout. You land on Sign in with the address ending in `next=...checkout`. Choose Create an account, leave the form empty and submit: the summary takes focus, each message sits under its field. Fill it in and submit: you arrive at checkout, signed in, with the cart intact. Sign out from the header and sign in again with a wrong password (one message), then the right one.
4. **Pickup purchase at 360 px.** At checkout choose Pickup, pick a branch, read the payment note (no online payment, unpaid, the accepted methods) and place the order. There is no sideways scroll, every control is easy to hit, and you land on the order page with a "placed" notice. The cart is now empty.
5. **Delivery purchase at 360 px.** Add a product, choose Delivery, fill the address (if you saved a default address in the JSON API, it is pre-filled), check the summary re-prices, and place the order. Leave the city empty first: the error shows beside the field and in the summary that takes focus.
6. **Stock short at checkout.** Put in more than the branch holds (or lower the stock in Admin in another tab). Place the order: nothing is created, the message names the product in plain words, an Update cart link is offered, and the cart is kept.
7. **Double click.** Press Place order twice quickly (or press Enter twice). Only one order exists afterwards (check My orders and the Admin list).
8. **Order list and detail.** Open My orders: newest first, the status filter and paging work, an empty filter shows the empty state. Open an order: lines, totals with the VAT line, fulfilment, payment status, and the progress steps with dates. Then in Admin move the order to the next step and reload: earlier steps are done, the current one is marked, later ones are upcoming. Paste another customer's order address while signed in: you see the same "not found" page as for a made-up id.
9. **The receipt printed to PDF.** Open Print receipt, press Print and choose Save as PDF at A5 and again at Letter: only the receipt prints (no header, footer or buttons), it fits the page, and it shows the VAT breakdown, payments and balance.
10. **A reset link for a customer.** In Admin, Customers, make a reset link for the customer, open it in a private window, set a new password: the page offers a link to the shop sign-in (not the Admin). Sign in with the new password. A staff reset link still points to the Admin sign-in.
11. **Admin and stock.** In Admin, Orders: both orders are there with the right totals. In Inventory, check the reserved quantity on the pickup branch and, for the delivery order, on the delivery origin branch.

## Batch 7.1 POS app (online): the tests that check it

PHPUnit (database tests):

| Rule | Test |
| --- | --- |
| Cashier, Manager and Admin load `/pos`; Staff gets the 403 page; a signed-out visitor is sent to `/pos/login` | `PosAppTest::testCashierManagerAndAdminLoadThePos`, `testStaffWithoutPosAccessGetsTheForbiddenPage`, `testASignedOutVisitorIsSentToThePosSignIn` |
| The config block holds the CSRF token and no secret; a name with `</script>` cannot end it | `testTheConfigBlockHoldsTheCsrfTokenAndNoSecret`, `testAMarkupInAPersonsNameCannotEndTheConfigBlock` |
| No POS page, script or stylesheet names another host | `testNoPosPageContainsAUrlToAnotherHost`, `testNoPosScriptOrStylesheetMentionsAnotherHost` |
| POS sign-in: same message for a wrong email and a wrong password, lockout at `LOGIN_MAX_ATTEMPTS`, CSRF on sign-in and sign-out, return to `/pos` | `testAWrongEmailAndAWrongPasswordGetTheSameMessage`, `testRepeatedFailuresLockThePosSignInAndEvenTheRightPasswordIsRefused`, `testSigningInAndOutNeedsACsrfToken`, `testSigningInReturnsToThePos` |
| `GET /api/v1/pos/terminals`: pos view only, active terminals only, open-shift flag | `testTheTerminalListHoldsOnlyActiveTerminalsWithTheirBranchAndShiftState`, `testTheTerminalListIsRefusedWithoutPosViewAndWithoutASession` |
| The snapshot carries the branch address; the shift answer carries the next receipt number | `testTheSnapshotCarriesTheBranchAddressForTheReceipt`, `testTheCurrentShiftAnswerCarriesTheNextReceiptNumberWhenAShiftIsOpen` |
| An `orgs/{slug}/pos/partials/receipt.php` file replaces the built-in receipt | `testAnOverrideOfTheReceiptPartialReplacesTheBuiltInOne` |
| The new GET pages load through the real router | `AdminRouterSmokeTest` (`/pos` and `/pos/login`) |
| The server's pricing and sale recomputation match 37 independently worked cases (`tests/fixtures/pos-pricing.json`) | `PosPricingContractTest` |

Node (`node --test`): `pricing.test.js` (the same fixture through `pricing.js`, rounding, VAT, tiers, discount order), `ticket.test.js` (merging lines, decimal step and minimum, tiers, search, stock badges, the ID last four), `tender.test.js` (change, split payments, exact, shortfall, references, quick amounts), `receiptno.test.js`, `barcode.test.js` (leading zeros, UPC and EAN), `outbox.test.js` (the two-function contract), `api.test.js` (CSRF header, envelope, error mapping, a 401 and a `csrf_mismatch` re-signing in and retrying with a fake fetch), `receiptdata.test.js`, `format.test.js` (money, quantities, keypad, dates in Asia/Manila, the sale JSON).

Not covered by any automated test: layout, touch, scanning, printing and the look of every screen. Those are the hand-check below.

## Stage 6 Batch 6.3b acceptance rules and the tests that check them (customer account pages)

PHP tests are in `tests/Database/ShopAccountPagesTest.php` (through the real router, middleware and services, with in-memory sessions, like `ShopAccountFlowTest`), `tests/Unit/ShopAccountMenuServiceTest.php` (the `account.menu` hook without a database) and `testAnAccountMenuExtensionLoadsAndAFailingOneIsIsolatedFromTheOthers` in `tests/Unit/ExtensionLoaderTest.php`. The pages call the same `CustomerAccountService` as the JSON API, so the service rules are tested once, in `CustomerAccountTest`; these tests check what the pages add: the guards, CSRF, ownership, redirects, messages and escaping.

| Rule | Test |
| --- | --- |
| A signed-out visitor is sent to the Shop sign-in with a safe `next` on all five page addresses, and the redirect carries no-store. | `testAGuestIsSentToSignInWithNextOnEveryAccountPage` |
| A staff-only session is treated like a guest; a write from a signed-out or staff-only browser (with a valid token) changes nothing and goes to sign-in. | `testAStaffSessionWithoutACustomerSignInDoesNotOpenAccountPages`, `testAWriteFromASignedOutBrowserChangesNothingAndGoesToSignIn` |
| After sign-in the visitor returns to the page they asked for. | `testAnAccountHomeSentToSignInComesBackThroughSafeNext` |
| Each page opens (200) with its content, the account menu, the current page marked, and no-store. | `testEachPageOpensForACustomerWithItsContentTheMenuAndNoStore` |
| The email is text, not a field. | `testTheEmailIsShownAsTextAndIsNotAFormField` |
| The header shows Account only when signed in, keeps My orders, and marks the current page. | `testTheHeaderShowsAccountOnlyWhenSignedInKeepsMyOrdersAndMarksTheCurrentPage` |
| Every write without a valid CSRF token is refused (403) and changes nothing. | `testEveryWriteWithoutAValidCsrfTokenIsRefusedAndChangesNothing` |
| The profile save changes name and phone only; a posted email or status changes nothing; the confirmation shows once; an error keeps the typed values and shows the summary with the focus mark. | `testASavedProfileChangesNameAndPhoneOnlyAndAPostedEmailChangesNothing`, `testAProfileErrorShowsTheSummaryFocusMarkAndKeepsWhatWasTyped` |
| Add, edit, make default and delete work through the pages; the first address is the default and a posted default flag is ignored. | `testAddEditMakeDefaultAndDeleteThroughThePages` |
| Deleting the default promotes the newest remaining address; exactly one default remains. | `testDeletingTheDefaultPromotesTheNewestRemainingAddress` |
| The limit of 10 is shown (no add form), enforced (409) and lifted by a delete. | `testTheLimitOfTenIsShownAndEnforced` |
| An address error shows inline messages and keeps the typed values; a refused edit changes nothing. | `testAnAddressErrorShowsInlineMessagesAndKeepsTheTypedValues` |
| Another customer's, an unknown and a malformed address id give one and the same 404 on edit, save, make default and delete, and change nothing. | `testAnotherCustomersUnknownAndMalformedAddressIdsAreTheSame404AndChangeNothing` |
| A wrong current password shows an error and counts towards the shared sign-in lockout (429 with Retry-After, even for the right password). | `testAWrongCurrentPasswordShowsAnErrorAndCountsTowardsTheSignInLockout` |
| The right current password changes it, regenerates the session id, keeps the customer signed in, is audited without any password in the entry, and the new password signs in. | `testTheRightCurrentPasswordChangesItKeepsTheCustomerSignedInAndIsAudited` |
| The password rules are the API's (the help text reads `PasswordPolicy`); no password is printed back; the page says other devices stay signed in. | `testThePasswordFollowsTheSamePolicyAsTheApiAndNothingTypedIsEchoed` |
| Names, labels and streets that hold markup are printed as text on every page, also on a refused form. | `testEveryPagePrintsMarkupAsText` |
| Every account response (pages, errors, 404, redirects) carries `Cache-Control: no-store`. | `testEveryAccountResponseCarriesNoStore` |
| `account.menu`: unchanged by default; an extension item comes after the built-in ones and gets text values only; unsafe or malformed items are dropped; labels are escaped. | `testWithNothingRegisteredTheMenuIsTheBuiltInItems`, `testAnExtensionItemComesAfterTheBuiltInOnesAndGetsOnlyText`, `testABrokenItemIsDropped`, `testTheAccountMenuHookShowsAnExtensionItemDropsBrokenOnesAndSurvivesAThrowingCallback` |
| `account.menu`: a throwing entry file is isolated by the loader; a callback that throws when the hook runs leaves the built-in menu. | `testAnAccountMenuExtensionLoadsAndAFailingOneIsIsolatedFromTheOthers`, `testACallbackThatThrowsWhenTheHookRunsLeavesTheBuiltInMenu` |

## Browser hand-check, Batch 6.3b customer account pages

No browser was used to build Batch 6.3b. The pages were tested through the router; layout, touch use, focus and screen-reader behaviour were not seen. Use a demo organization (below it is `demo`) and two customer accounts, A and B. Check at normal width and again at 360 px (DevTools, device toolbar, width 360).

1. **Account link.** Signed out, the header has no Account link. Sign in as A. The header shows Account and My orders, and Sign out. Choose Account: the page "My account" lists Profile, Addresses, Password and My orders as large buttons, and Account in the header is underlined.
2. **Profile.** Open Profile. The email is shown as plain text with a note that it cannot be changed. Change the full name and the phone number, Save. The page returns to Profile with "Your profile was saved." once; reload: the message is gone and the new name and phone are still there. Try an empty name: the red summary appears at the top, keyboard focus is on it, and the link in it jumps to the Full name field.
3. **Two addresses and checkout.** Open Addresses ("0 of 10 addresses saved."). Add a first address; it is marked Default. Add a second one and choose Make default on it; only the second shows the Default mark. Put an item in the cart, go to Checkout, choose Delivery: the delivery form is filled from the second address.
4. **Delete the default.** On the Addresses page open Edit on the default address, read the note under Delete this address, and delete it. The other address is now the default. Open checkout again: it uses that one.
5. **The eleventh address.** Add addresses until the page says "10 of 10 addresses saved. You have reached the limit." and the Add an address form is gone. Delete one: the form comes back.
6. **Password.** On Password type a wrong current password with a valid new one: an error on the current password, nothing typed is shown back in any box. Type the right current password with a new one that is too short: an error on the new password. Then the right current password with a good new one twice: "Your password was changed." and you are still signed in. Sign out and sign in with the new password (the old one is refused). Note: other devices stay signed in after a change; the page says so.
7. **Lockout.** (Use a spare account.) Enter a wrong current password until the page says too many attempts; the right password is then refused too, and sign-in is locked for the same account for a while.
8. **360 px.** Every page (account home, Profile, Addresses, Edit address, Password, and the header on any page): no sideways scrolling, the header wraps with Cart, Account, My orders and Sign out still reachable and at least 44 px tall, the account menu wraps, address buttons wrap under the address, and the form buttons span the width.
9. **Another customer's address.** As B, add an address and copy the link of its Edit button. Sign out, sign in as A and open that address: the page says it could not find that address (404), shows nothing of B's, and A's addresses are unchanged. Change the last part of the link to a made-up text: the same page.
10. **Signed out.** Sign out and open `/demo/shop/account/addresses` directly: you land on Sign in, and after signing in you are back on Addresses.
11. **Keyboard and screen reader.** Tab through the Addresses page: every label is read with its field, Edit and Make default say which address they belong to, and after a failed submit focus is on the error summary.
12. **Back button.** After a change, press the browser Back button and reload: the browser does not ask to resend the form (the page redirects after a change) and nothing is repeated.

## Browser hand-check, Batch 7.1 POS app (online)

Use a Chrome or Edge window and a Cashier account for the demo organization (the seed's `casey` cashier or one you add under Team). Have at least one terminal, a branch with an address, products with stock, a product that allows decimal quantities (for example sold by the kilo), one product with a quantity tier, one product with 0 on hand, a barcode on at least two products, and the senior and PWD discount rules switched on. Open the browser's developer tools Network tab and check that every request goes to your own site.

1. Open `/demo/pos` signed out: you land on the POS sign-in. Sign in with a wrong password and with an unknown email: the same message shows both times and the email you typed stays. Sign in as the Cashier: you return to the POS. Sign in as a Staff account: the 403 page.
2. Choose a terminal. Reload the page: the terminal is remembered and you go straight to the shift screen or the selling screen. Open the **Terminal** tab to choose again.
3. On a terminal with no open shift, **Open shift** with `2000`: the keypad and the keyboard both work, and the status bar shows the terminal code, your name, "Open since" time, a clock in Philippine time, **Online** and **0 waiting**. Open the same terminal as another cashier (second browser): you see the plain "another cashier has a shift open" message and cannot sell.
4. Selling with the keyboard only: press Tab to reach a product, press Enter to add it, use the plus and minus buttons and the quantity box with the keyboard, press Tab to **Discount** and **Pay**. The focus ring is visible at every step and never gets trapped.
5. With the pointer or a hand held scanner (or by typing digits on the keyboard): type a product's barcode digits and press Enter: one unit is added and the box is empty. Type a barcode that does not exist: a clear red message. Type a barcode that starts with zeros: it finds the right product and not another. Type a product name: the grid narrows.
6. Add the product sold by the kilo: it starts at its minimum. Type `1.5` in its quantity box; type `1.33` (not a multiple of the step): a message and the quantity is unchanged. Add the tiered product up to its tier: the line shows the tier price and its name.
7. Add the product with 0 on hand, and ask for more than is in stock: an **Out of stock** or **Low stock** badge on the tile and a note on the line, but nothing blocks the sale. After paying, the receipt dialog says the sale was flagged for review, and the sale shows as **Needs review** in Admin, POS sales.
8. **Discount**, choose Senior citizen: it asks for the last 4 characters only. Leave it empty (refused), type a whole ID number (refused), type `ab12` (accepted, shown in capitals on the receipt). The ticket shows the discount and a smaller total. Choose **No discount** to remove it. With no active rule the dialog says so.
9. **Pay**: a split payment with GCash for part (it asks for a reference) and Cash for the rest. Cash shows the exact amount and round-up buttons; type more cash than is due: **Change due** appears in large type and **Complete sale** is on only when the payments cover the total. Complete the sale: the receipt shows organization, branch and address, terminal, receipt number, date and time in Philippine time, cashier, each line as quantity times price, the discount, VAT, total, payments, cash given and change.
10. **Print**: choose Save as PDF, paper width 80 mm (or the Epson roll), margins none: only the receipt prints, 80 mm wide, in black on white, and nothing of the POS screen. Then **New sale**: the ticket is empty and the search box has the focus.
11. Open the **Receipts** tab: the sale is listed with its receipt number, time and total. **Reprint** opens the same receipt from the server; it still shows the cash given and the change, because this tab remembers them. Reloading the page keeps the list; closing the tab starts a new list.
12. Unplug the network (or tick Offline in the developer tools) and press **Complete sale**: the sale is not sent, the payment dialog says so, the ticket is untouched and the button reads **Retry**; the status bar says **Offline**. Reconnect and press Retry: the sale is saved once only (check POS sales in Admin).
13. Session timeout during a sale: ring up a ticket, open Pay, then in another tab sign out of the same account (or wait out the session). Press **Complete sale**: a sign-in box opens over the payment. Try a wrong password (the message shows), then the right one: the sale is saved, its receipt shows, and the ticket was never lost. Press **Not now** instead: the payment dialog stays and the ticket is kept.
14. Open the **Close shift** tab: type the counted cash, press **Close shift**, and confirm. The screen shows expected cash, counted cash and the variance in words, then **Back to the shift screen** offers Open shift again. Check the numbers against Admin, POS sales.
15. **Sign out** with a ticket on screen: you are asked first. Signing out returns to the POS sign-in.
16. Layout. At **1024 by 768** the products and the ticket sit side by side, nothing scrolls sideways and every button is easy to hit. At **768 by 1024** the ticket is a bar at the bottom showing the item count and total: tap it, the ticket slides up (quickly, and with no movement if the system asks for reduced motion), review, and Pay. At **390 pixels** wide the same bottom bar works, the status bar wraps without hiding anything, and the payment dialog, keypad and receipt are usable.
17. Zoom the page to 200 percent and use a screen reader for one sale: totals and messages are announced, buttons have names such as "One more Coffee 250 g", and the dialogs keep the focus inside.
18. On a tablet with no hardware keyboard note whether the on-screen keyboard opens after every tap on a product (the search box keeps the focus for scanners). Report this if it gets in the way.

## Batch 7.2 POS offline layer: the tests that check it

PHPUnit (`SwOfflineTest`, plus one block in `AdminRouterSmokeTest`):

| Rule | Test |
| --- | --- |
| `GET /{org}/pos/sw.js` with no session returns 200, `application/javascript`, `Cache-Control: no-cache` and `Service-Worker-Allowed: /{org}/pos` (the page has no trailing slash, so the scope needs the header) | `SwOfflineTest::testTheWorkerIsServedWithoutASessionWithTheHeadersThatMakeTheScopeWork`; the smoke test requests it signed out |
| An unknown organization has no worker; POST is refused | `testAnUnknownOrganizationHasNoWorker`, `testThePostMethodIsNotAllowed` |
| The worker carries a cache name made of the organization and a content hash, the media cache name and the 400-picture limit | `testTheWorkerCarriesACacheNameForThisOrganizationAndAVersion` |
| The precache list holds only same-origin paths: none to another host, none protocol-relative, none under `/api/`, no repeats | `testThePrecacheListHoldsOnlySameOriginAddressesAndNothingFromTheApi` |
| The list holds the shell page, every script and stylesheet the rendered shell and layout load, every script published under `pos/js`, the fonts `fonts.css` names, and the branding stylesheet | `testThePrecacheListHoldsTheShellAndTheScriptsAndStylesTheShellAndLayoutLoad` |
| `public/assets/pos/js` is in step with `templates/pos/assets/js` (the publish script was run) | `testTheScriptsInTheListAreTheSameFilesTheTemplatesPublish` |
| The worker source holds no CSRF token, no user name or email or id, no password, no session value, and is identical for a signed-in and a signed-out visitor | `testTheWorkerSourceHoldsNoTokenNoNameAndNoSessionValue` |
| The template makes no external request, strips the token and name from the saved shell, never calls skipWaiting or claim, and has one placeholder | `testTheWorkerTemplateMakesNoExternalRequestAndKeepsNoSecretInTheCache`, `testTheWorkerSourceIsPlainAsciiJavaScript` |
| The page registers the worker with the explicit scope `{posBase}` after load, and sign-out asks the worker to forget the shell | `testThePageRegistersTheWorkerWithTheExplicitScopeOfThePageItself` |
| The cache name changes when any kept file changes (a new deployment); an organization's own script wins; fonts come from `fonts.css`; a name that is not a slug is refused | `testTheCacheNameChangesWhenAnyKeptFileChanges`, `testAnOrganizationsOwnScriptWinsAndFontsComeFromFontsCss`, `testAnOrganizationNameThatIsNotASlugIsRefused` |

Node (`node --test` from the project root; all written against the in-memory store in `store.js`, which has the same interface as the IndexedDB adapter in `idb.js`, and with a fake clock, fake fetch and a fake Cache API):

| Rule | Test file |
| --- | --- |
| Queue and sync loop: sales go out in receipt-number order; a 201 and an idempotent duplicate answer remove the sale and keep a compact record; a 5xx or network error keeps it and backs off 5 s, 15 s, 45 s, then every 2 minutes (the 30 s timer does not cut a backoff short); a 409 or 422 moves that sale to needs attention while later sales continue; a 401 pauses and resumes (also with the real `api.js` sign-in dialog); a crash between send and removal resends harmlessly; `pendingCount`; no delete function exists | `outbox.test.js` |
| Receipt counter: starts from the shift's number, formats like `T3-000123`, increments inside one transaction, never repeats across simultaneous submits or across two outboxes on one store, never goes back for the same shift; a failed queue write loses nothing and gives the number back | `counter.test.js`, `outbox.test.js` |
| Close-shift and sign-out guards (queued, sending and needs-attention all block; other shifts do not block closing); the messages that opening and closing a shift need a connection | `guards.test.js` |
| Snapshot cache and banner: download stores the snapshot with etag and time; offline or a failed download uses the stored copy and its age; no copy and no connection says so; banner states ok, warning past 24 hours, missing; thumbnail addresses (at most 400) and warming that ignores failures | `snapshot-cache.test.js` |
| Heartbeat with a fake clock and fake fetch: a ping every 20 s only when idle, real traffic counts as contact, a dead connection is found while `navigator.onLine` still says online, `api.ping` | `heartbeat.test.js` |
| One tab: Web Lock named after the organization and terminal, BroadcastChannel fallback; the page's worker registration (explicit scope, after load, quiet failure) and the sign-out message | `lock.test.js` |
| The worker's logic in a vm with a fake Cache API: the saved shell has no token and no name, redirects and errors are never cached, `/api/` and the sign-in page are left to the network, cache first for assets, thumbnails limited and only with `?thumb=1`, sign-out deletes the shell, activate deletes old versions only | `worker.test.js` |
| Nothing sensitive can be written to the store (tokens, passwords, CSRF values, sessions, cookies, at any depth), and none reaches it in a full sale flow | `store.test.js`, `outbox.test.js` |
| A sale made offline prints its receipt from the priced ticket with the number it took, and the same receipt can be reprinted from the store before and after it is sent | `localsale.test.js` |

What these tests do not prove: no browser, no service worker and no real IndexedDB were used. `worker.test.js` runs the worker's code against a fake Cache API, and the Node tests run the outbox against the in-memory store. How the real worker installs and controls a page, and how the real IndexedDB adapter behaves, is proven only by the hand-check below.

## Browser hand-check, Batch 7.2 POS offline layer

Use Chrome or Edge with the developer tools open (Application and Network tabs), the demo organization, a Cashier account, a terminal, and a product that has less stock on hand than you will sell. The page must be served over HTTPS or from `localhost` (browsers allow service workers on no other address).

1. Sign in at `/demo/pos/login` as the Cashier, choose a terminal, open a shift. In Application, Service Workers, the worker for `/demo/pos` shows as activated. A worker controls a page after its first reload, so reload once: the page is then listed under Clients. In Storage, IndexedDB, the database `gfh-pos-demo-pos` holds the snapshot and the shift.
2. Reload once online, then set Network to Offline and reload: the POS still loads, with fonts and styles, on the sell screen, with the snapshot age banner and the Offline pill.
3. Offline, make three sales (one with a senior discount, one split tender, one that sells more than the stock on hand). Each prints its receipt with a number `T?-000nnn`, consecutive. The badge shows 3 waiting.
4. Try Close shift and Sign out: both are refused with a link to the sync screen.
5. Set Network back to Online. The badge counts down to 0 by itself within a minute. In Admin, POS sales shows exactly three new sales, once each, with the same receipt numbers, and the oversell is in the review queue.
6. Repeat step 3, then close the tab while offline and reopen `/demo/pos` online: the three sales are still waiting and then upload once each. Kill the tab in the middle of a sync and reopen: no sale is doubled.
7. Open the POS in a second tab: it refuses with a message. Close it.
8. Open the POS on a second browser profile and a different terminal at the same time: the receipt prefixes differ and no number repeats.
9. Make a queued sale fail on purpose (for example change its receipt number in Application, IndexedDB to one already used) and sync: it moves to Needs attention with the reason, and the next sale still uploads.
10. Sign out with an empty queue: the cached shell page is removed from Application, Cache Storage.
11. Check sizes 1024 by 768, 768 by 1024 and 390 pixels wide for the sync screen and the banners.

Also worth a look while you are there (not numbered because nothing here can fail silently): in Cache Storage, the saved copy of `/demo/pos` contains no CSRF token and no cashier name (open it in the Network or Cache Storage preview and search for your name); nothing under `/demo/api/` is ever in Cache Storage; Local Storage and Session Storage hold no token.

## Cost-leak fix: the customer order API (tests that check it)

Rule: a signed-in customer never receives a cost, margin or profit field, or a staff user id, from any JSON route. `GET /api/v1/orders/{id}`, `GET /api/v1/orders` and `POST /api/v1/checkout` read orders through `ShopOrderService`, whose field lists (`ORDER_FIELDS`, `LINE_FIELDS`, `PAYMENT_FIELDS`, `SHIP_TO_FIELDS`, `LIST_FIELDS` and the API additions) are the same ones the Shop's order pages use. The staff routes and the Admin and POS screens are unchanged.

PHPUnit (`tests/Database/ShopAccountFlowTest.php`): `testTheCustomerOrderEndpointNeverReturnsCostsOrStaffIdsInAnyStatus` (one data set each for placed, confirmed, ready, out for delivery, completed with a snapshotted cost, a completed delivery order and cancelled, each with a payment and history written by a staff user; the response is checked for forbidden keys at any depth and the raw body for the staff id, the cost value and the staff cancellation reason), `testTheCustomerOrderKeepsTheFieldsTheShopAndTheDocsNeed` (the exact shape in `docs/api.md`), `testTheOrderListAndTheCheckoutAnswerAreCustomerSafeToo`, `testAnotherCustomersOrderIsStillA404AndAGuestIsStillRefusedOnTheCustomerRoutes`, `testTheStaffOrderEndpointStillReturnsCostsAndStaffIdsAfterFulfilment`, and `testTheCustomerApiAndTheShopPagesShareOneWhitelist` (the page and the API are built from the same field lists, no list names a forbidden key, and `CartController` never calls `getOrder()` or `listOrders()` itself).

Not covered: the step `in_production` (it needs a made-to-order line; the other statuses use the same code path).

Break-it proofs (each file copied first, broken, the first failing line seen, restored from the copy with the hash checked, then rerun green): the whitelist removed from `CartController::myOrder` fails the leak tests; removed from the `POST /checkout` answer fails `testTheOrderListAndTheCheckoutAnswerAreCustomerSafeToo`; applied to the staff `OrderAdminController::show` fails `testTheStaffOrderEndpointStillReturnsCostsAndStaffIdsAfterFulfilment`.

### Browser hand-check, cost-leak fix

1. Sign in to the Shop as a customer who has a fulfilled order and open it (`/{org}/shop/orders/{id}`). It must look exactly as it did before: lines, totals, VAT line, payments, timeline and the print receipt.
2. Open the same order in Admin (`/{org}/admin/orders/{id}`). The staff view must still show the line costs, who recorded each payment and who moved each step.
3. Optional: while signed in as the customer, open `/{org}/api/v1/orders/{id}` in the browser. The JSON must have no `unit_cost`, `recorded_by`, `changed_by` or `refund_review`.

## Batch 8.2a demonstration extension: the tests that check it

Written and verified in the sandbox; owner check pending. PHPUnit 11: 197 unit tests (26380 assertions) and 477 database tests (7349 assertions); Node 239 passing.

- `tests/Database/CareNotesExtensionTest.php` goes through the real App, router and middleware. Feature on: the Admin navigation holds the item, the product form shows the tab, saving stores the note (escaped on the Shop page, never in the attribute table), emptying it removes the section. Feature off: none of the three appears, the stored note is kept and hidden (also after a Details save), and it is back when the feature is switched on again. Also: the 200-character limit and control characters, the section heading setting, a cashier does not see the item, the Details form keeps the note, a name starting `ext_` is refused in the attribute list, and the public API and the Shop filters leave `ext_` attributes out.
- `tests/Unit/CareNotesBrokenExtensionTest.php`: the care-notes entry file throwing is reported once, leaves no hook behind and does not stop another extension. It runs at loader level; a page-level test of a throwing entry file is not included.
- `tests/Unit/ExtensionAttributesTest.php`: the `ext_` rule.
- Break-it proofs run: (a) the `product.detail.sections` hook not registered (4 CareNotes tests fail), (b) the loader ignoring the feature (2 fail: off still shows the section and stores a note). Each file was backed up, broken, restored from the backup, its hash checked and the tests rerun green.

## Browser hand-check, Batch 8.2a demonstration extension

1. Switch the feature on for `demo`: run the "On" command from `docs/extension-guide.md` section 6 (it asks for the `gfh_migrator` password).
2. Sign in to `/demo/admin` as admin. The header has "Care notes"; it opens the Products list. Open any product: there is a "Care notes" tab after the existing ones.
3. Type `Wipe with a damp cloth` and Save care note. You land back on the Care notes tab with a saved message. Open `/demo/shop/products/{that product}`: a "Care notes" section shows the text, after the attribute table, and the attribute table has no extra row.
4. Type 201 characters: the page shows "Enter up to 200 characters." under the field and keeps what you typed; the old note stays.
5. Open the Details tab and Save details without changes: the Care notes tab still shows the note. In the attribute list there is no `ext_care_notes` row.
6. Sign in as a cashier: no "Care notes" item.
7. Run the "Off" command. Reload Admin and the Shop page: no item, no tab, no section, no trace of the text. Run "On" again: the note is back.
8. Check the tab at 390 pixels wide and with the keyboard only (Tab to the field, Enter to save, the error is announced).

## Batch 8.1a demo catalog, photos and seed guards: the tests that check it

PHPUnit (`DemoCatalogSeedTest`; it runs seeds 0001 and 0002 inside the test transaction and deletes the photo files it wrote):

| Rule | Test |
| --- | --- |
| The demo has 24 products, the four root categories (Beverages, Pantry and Supplies, Home Appliances, Furniture and Decor), second-level categories under the two new lines, and no brand name that starts with the platform name | `testCatalogHasTwentyFourProductsAcrossThreeLines` |
| There are decimal-quantity variants (step 0.100, minimum 0.200 on the new one), at least four quantity price tiers, and batch-tracked food with expiry dates in the future | `testDecimalVariantsTiersAndBatchesExist` |
| Every product has a primary photo; `GET /media/demo/{id}` returns 200, `image/jpeg`, real image bytes of 30 KB or less for all 24, and the thumbnail is smaller | `testEveryProductHasAPrimaryPhotoThatTheMediaRouteServes` |
| The same arguments draw the same picture bytes; a second view, another product or another line differs; initials skip small words | `testPhotosAreDeterministicAndDistinct` |
| Running both seeds again adds no row to eleven catalog and stock tables and writes no photo file | `testRunningTheSeedsAgainCreatesNothingNew` |
| On hand equals the sum of the movements for every variant; every receipt movement belongs to a purchase order and sums to the lines' received quantity; the only negative branch stock is the oversell seed 0001 records on purpose (KN-ESP-250 at SLY-HUB) | `testStockOnHandMatchesTheMovementsAndEveryReceiptTracesToAPurchaseOrder` |
| The catalog seed refuses every slug but `demo` (`acme`, `Demo`, empty, null), through the class and through the seed file, and changes nothing | `testTheSeedRefusesAnyOtherSlug` |
| `SeedRunner` hands the slug to each PHP seed as a fourth argument (null when the caller gives none), and a seed that declares three parameters still works | `testSeedRunnerHandsTheSlugToEverySeed` |
| `SeedCommand` with `--demo --org=<anything but demo>` returns 2 before any seed runs (it prints one line to the error stream, which shows in the PHPUnit output) | `testSeedCommandRefusesDemoWithAnotherOrganizationBeforeAnySeedRuns` |

## Browser hand-check, Batch 8.1a demo catalog and photos

After the reset in `docs/reset-demo.md` (step 10 ends with `3 seed file(s) run`):

1. Open `/demo/shop/products`: 24 products, every card has a coloured picture with initials, and the filters list Home Appliances and Furniture and Decor with their sub-categories.
2. Open the Digital Rice Cooker 1.8L: two variants (White, Graphite) and a second picture. Open the Air Fryer: the "Buy 2 or more" price shows. Open Dried Mango Cheeks, bulk per kg: quantity steps of 0.1 kg, minimum 0.2.
3. In Admin, Products shows 24 products with thumbnails; Inventory shows the new variants at Talisay, Bacolod and (food only) Silay; Procurement lists the three opening purchase orders per supplier.
4. In the POS app (online), search for a rice cooker: the product tile shows its picture.
5. Run `php bin/seed.php --demo --org=acme`: it prints one line and stops without touching a database.

## Batch 8.2b skeleton, demo override and make-org: the tests that check it

Written and verified in the sandbox; owner check pending. PHPUnit 11: 213 unit tests (26510 assertions) and 509 database tests (7877 assertions); Node 243 passing.

- `tests/Unit/OrgSkeletonTest.php`: every skeleton folder has a README; no organization name anywhere in the skeleton (content or file names); no `.php` file and nothing but READMEs in the template, extension and seed folders; with a copy of the skeleton installed as an organization every core template still resolves to `templates/`; `branding.example.json` passes `BrandingCss::build` with nothing ignored. The copier: same files and content; never overwrites (an existing folder or file is refused, nothing merged, a second copy refused); bad slugs create nothing; a missing skeleton is refused; a symbolic link in the skeleton is not followed. The default `home-intro` partial prints nothing.
- `tests/Database/MakeOrgFromSkeletonTest.php` runs `MakeOrgCommand` in a temporary root holding a copy of the skeleton, with the registry in the test core database (no real `orgs/` folder is created): copy, registration and remaining steps; migrations run when the connection works (the runner is injected, so no real migration runs); exit 1 and the steps when the migration fails or throws, organization still registered; an existing folder is refused before anything is registered; bad slugs; no connection on the command line; the flag cannot be combined with `--update-connection`; without the flag nothing changes. The last test registers a second organization with its own branding and checks, through the real App, that `/{slug}/shop/products` shows its name and branding and that its home page has no demo text.
- `tests/Database/DemoHomeOverrideTest.php`: the demo organization's home page shows the introduction (between the hero and the new-arrivals section, name escaped); another organization's does not; with the override file removed (on a temporary copy) the locator and the rendered partial fall back to the empty default.
- Break-it proofs run: (b) the organization override lookup ignoring `orgs/` (2 DemoHomeOverride tests fail); (c) `make-org` overwriting an existing folder (the copier test and the make-org refusal test fail). Each file was backed up, broken, restored from the backup, its hash checked and the tests rerun green.

## Browser hand-check, Batch 8.2b skeleton, demo override and make-org

1. Open `/demo/shop`: under the hero a section "Welcome to the demonstration shop" with a link "See what Demo Organization sells"; then the category tiles and new arrivals as before. Open the home page of any other organization: no such section.
2. Create the database and roles for a new organization as in `docs/setup.md`, then run (PowerShell, `GFH_ORG_CONNECTION` set in the session):
   `php bin/make-org.php --slug=second-shop --name="Second Shop" --short-name=Second --from-skeleton --branding='{"primary":"#0B6E4F","primary_strong":"#084C38"}'`
   Expected: connected, registered, `Copied orgs/_skeleton to orgs/second-shop`, the migrations run (or a clear message and exit code 1 if `MIGRATOR_URL_SECOND_SHOP` is missing), then the remaining steps with `second-shop` filled in.
3. Run the same command again: it stops at once with "already exists", registers nothing and changes nothing in `orgs/second-shop`.
4. After the remaining steps (grants, a staff account), open `/second-shop/shop/products` and `/second-shop/shop`: its own name, green buttons, no demonstration text. Check at 390 pixels wide.
5. Open `orgs/second-shop/`: README.md files, `branding.example.json`, and no `.php` file.
6. Delete `orgs/demo/shop/partials/home-intro.php` temporarily and reload `/demo/shop`: the introduction is gone; put the file back.

## Batch 8.1b demo history: the tests that check it

PHPUnit (`DemoHistorySeedTest`, which runs seeds 0001 to 0003 once inside the shared transaction and rolls back in `tearDownAfterClass`; plus `SeedRandomTest` in the unit suite):

| Rule | Test |
| --- | --- |
| History covers about 119 days, with at least 200 past online orders, 900 POS sales, 100 received purchase orders, closed shifts and sales on both terminals, receipts at all three branches, and every history sale inside its shift | `testHistoryCoversAboutFourMonthsOverThreeBranchesAndTwoTerminals` |
| Orders show several stages, the payment methods cash, GCash, Maya, card and COD, split tenders, discounts and cancellations; the only needs-review sale is the oversell from 0001; customers are example.test; order and receipt numbers are unique | `testOrdersHaveSeveralStagesPaymentMethodsAndCancellations` |
| On hand equals the sum of the movements for every variant; sale movements equal the POS and online order lines; every receipt belongs to a purchase order; final stock and the running balance after every movement are never negative except SLY-HUB espresso | `testStockOnHandEqualsTheMovementsAndNothingGoesNegative` |
| Movements are dated across the history, opening receipts come before the first sale, no sale movement is in the future | `testMovementsAreDatedAcrossTheHistoryWithOpeningReceiptsFirst` |
| No clock trigger or function exists afterwards, only the two guard triggers remain on `stock_movements`, and an UPDATE of a movement is still refused | `testNoClockTriggerRemainsAndTheAppendOnlyGuardStillHolds` |
| Running all seeds again adds no row to fourteen tables, stops at the anchor within seconds and leaves no trigger | `testRunningTheSeedsAgainCreatesNothingNew` |
| The history seed refuses `acme`, `Demo`, an empty slug and null, through the class and through the seed file, and changes nothing | `testTheSeedRefusesAnyOtherSlug` |
| The seed needs the owner of `stock_movements` (the migrator); the connected role is that owner and not the application role | `testTheSeedNeedsTheMigratorRole` |
| The monthly report shows net sales, orders and gross profit above zero for this month and the two before, with a daily breakdown | `testMonthlyReportsShowSalesForEachOfTheLastThreeMonths` |
| The dashboard shows 30-day orders, net sales, gross profit, cost completeness over 90%, at least 25 days with sales in the chart, orders in stages and month-to-date sales | `testDashboardShowsData` |
| The random generator repeats for the same seed, its sequence is pinned, ranges and weights hold | `SeedRandomTest` |

The test that the seed refuses a connection that is not the table owner is a sandbox proof, not a PHPUnit test, because the test run has only the migrator connection: connect as the application role and call `DemoHistorySeeder::run('demo')`; it throws "only runs as the migrator role".

## Browser hand-check, Batch 8.1b demo history

After the reset in `docs/reset-demo.md` (step 10 ends with `3 seed file(s) run`):

1. Admin Dashboard: gross profit, net sales and orders for today, the month and the last 30 days are not zero; the 30-day chart has a bar or point for almost every day; Order stages show orders in several stages.
2. Admin Reports, month view: this month, last month and the month before each show net sales, orders and gross profit, with a day-by-day table; the year view shows July to the current month.
3. Admin Orders: a few hundred orders, most completed, some cancelled, a handful still open; open one old order and check the history shows steps over several days and the payment date matches.
4. Admin POS sales: about a thousand sales on both terminals, with receipt numbers that rise with time, some with a senior or PWD discount, some paid with two methods, and one needs-review sale.
5. Admin Inventory, Ledger for one variant: movements run from about four months ago (an opening receipt first) to today, and the balance never goes below zero except the espresso at Silay. Open Procurement: received purchase orders dated across the months and one still open.
6. Customers: 27 customers (the 3 from seed 0001 and 24 new ones with example.test emails), most with past orders.

## Batch 8.3a hook isolation and extension checkout fields: the tests that check it

Written and verified in the sandbox; owner check pending. PHPUnit 11 (Linux, PHP 8.5.13, PostgreSQL 18.7): 928 tests, 38991 assertions, plain OK; Node 254 passing (243 before this batch). The sandbox ran every test, so the Windows symlink skip is the only difference to expect on the owner's machine.

Part A, a throwing hook callback must not break the page:

- `tests/Unit/HooksIsolationTest.php`: with nothing registered every hook name leaves every value unchanged; with callbacks that do not fail the result is exactly what they return; each of ten kinds of `Throwable` (exceptions, `Error`, `TypeError` from a wrong signature, `ArgumentCountError`, `DivisionByZeroError`, a warning turned into an exception, `JsonException`, `PDOException`) is skipped, the value from before it is kept and the later callbacks run, for one hook and for every name in `Hooks::NAMES`; `HttpException` (422 with its field messages, and the other statuses) passes through, ends the hook and is not logged; the log entry names the hook, the extension (or the closure's file and line, or class and method), the exception class and message, and holds no stack trace and no context value; one entry per request and callback however often the hook runs; the message is one line, cut at 300 characters, with credentials in an address or in `password=`, `token=` pairs masked; a log that throws, and no log at all, change nothing; a result of another type (`null`, string, int, float, bool, object) is ignored and logged once; the loader registers each callback under its extension key.
- `tests/Database/HookIsolationPageTest.php` loads the test-only extension `tests/fixtures/extension-root/extensions/throwing-hooks` into the organization's own registry and reads `storage/logs/app.log`: the Shop home, a Shop product page and the Admin dashboard answer 200 when a navigation callback throws or a sections callback returns a string, the callbacks around the broken one still show their items, the page has no exception text, a request logs the failure once, two requests log twice; with no extension the pages are unchanged and nothing is logged.
- `tests/Unit/ShopAccountMenuServiceTest.php` (6.3b) changed on purpose: a callback that returns a string now leaves the built-in menu instead of no menu, and a well-behaved callback still adds its item when another one throws; `ShopAccountMenuService` lost its own catch because `Hooks::filter` does it.
- Break-it proofs run (a) the catch of `\Throwable` removed from `Hooks::filter`: 4 page tests fail, first line `HookIsolationPageTest::testTheShopHomeStillAnswers200WhenANavigationCallbackThrows` "Failed asserting that 500 is identical to 200."; (b) `HttpException` caught too: `CareNotesExtensionTest::testATooLongNoteIsRefusedWithAMessageAndKeepsTheOldNote` "Failed asserting that 302 is identical to 422."

Part B, extension checkout fields:

- `tests/Unit/CheckoutFieldServiceTest.php`: each type normalized with its defaults; 27 kinds of bad definition (id, label, type, `required`, `help`, options, `max_length`, not an object) each ignored and logged with its reason while the good fields stay; a duplicate id keeps the first and logs once however often the hook is read; at most ten fields; a throwing or wrong-type `checkout.fields` callback leaves no fields; the posted values: required, blank, `max_length` in characters, select options, plain text (tags, control characters, bad UTF-8, a line break in a one-line field refused; `<` before a space or a digit, `&` and quotes allowed; a textarea keeps line breaks and tabs), checkbox forms, a non-string value, an unknown id refused and never echoed, nothing posted gives every declared id blank, a value that fails a rule is blank and never reaches a hook.
- `tests/Database/CheckoutFieldsTest.php` (real router, customer sign-in and CSRF, test-only extension `tests/fixtures/extension-root/extensions/checkout-fixture`; the care-notes extension is not involved): with no fields `GET /checkout/options`, the checkout page and the order are as before and every posted id is refused; the options hold the good definitions in their normalized shape and the five bad ones are logged once each; the checkout page answers 200; a throwing or sloppy `checkout.fields` callback leaves the other fields; valid values place the order, reach `checkout.adjustments` as the checked values (every declared id, trimmed, typed) and a ticked box adds the 30.00 fee to the total; blank optional values are passed blank; the values are not in the order row; nine kinds of bad value give a 422 on `checkout.{id}` with its message, no order, no reservation, and the hook never sees them; all problems come at once; `POST /cart/price` never fails for a half-filled form and the hook sees only valid values; the price shown is the price charged.
- `tests/js/shop-checkout-fields.test.js` (11 tests) and the changed `tests/js/shop-checkout-model.test.js`: with no fields the request bodies are exactly what they were; each type is accepted, malformed definitions dropped, at most ten kept; the `checkout` object holds trimmed text and true/false only; `checkout.{id}` errors are kept under their own key; each type is described as the right control with its label tied to it (`for`/`id`), `aria-describedby` and `aria-required`, ids unique and clear of the address fields; text from a definition never becomes markup in the description tree.
- Break-it proofs run (c) validation of the posted values skipped in `OrderService::createOrder`: 12 tests fail, first `CheckoutFieldsTest::testWithNoFieldsAnyPostedIdIsRefusedAndNothingIsOrdered` "Failed asserting that 201 is identical to 422."; (d) `PricingService` no longer passing the values to `checkout.adjustments`: first `CheckoutFieldsTest::testValidValuesPlaceTheOrderAndReachTheAdjustmentsHookAndTheFeeThatDependsOnThem` "Failed asserting that two arrays are identical." (3 tests fail). Each file was backed up, broken, restored from the backup, its hash checked and the tests rerun green.
- Not covered by an automated test: the checkout page is built in the browser, so `checkout.js` itself (placing the fields, sending the values, repricing on change) is covered by the hand-check below. In the sandbox the field builder was also run once through `jsdom` outside the repository (not a browser): labels tied to inputs, hostile label text appears as text and creates no element, ids unique.

## Browser hand-check, Batch 8.3a hook isolation and extension checkout fields

Use a copy of the demo organization, not real data. The two fixtures break or add things on purpose and must be removed afterwards.

1. Nothing changes without an extension: open `/demo/shop/checkout` (signed in, one item in the cart) at 360 pixels wide. The form is as before: no "More about your order" group.
2. Checkout fields: copy the folder `tests/fixtures/extension-root/extensions/checkout-fixture` to `extensions/checkout-fixture`, switch the feature `checkout_fixture` on for `demo` (the "On" command of `docs/extension-guide.md` section 6 with that key), and reload the checkout page. A group "More about your order" shows four fields after the delivery choice: Gift note (a multi-line box, help text "Printed on a card."), Company (marked "(required)"), Time slot (a list that starts with "Choose an option") and Gift wrap (a tick box). Nothing from the five bad definitions shows. At 360 pixels nothing runs off the screen and no sideways scroll appears.
3. Click each label: the matching input is focused. Tab through the form with the keyboard only.
4. Tick Gift wrap: the order summary shows an extra 30.00 fee (assembly) and the total rises by 30.00; untick it and it goes away.
5. Leave Company empty and press the order button: the error summary at the top lists "Company is required." and the link jumps to the field, where the message shows under it. Type 21 characters in Gift note: "Gift note must be at most 20 characters." (the box itself stops at 20; paste to test). Type `<b>hi</b>` in Company: "Company must be plain text: no tags and no control characters." Nothing is ordered after any of these.
6. Fill Company with `Smith & Sons`, pick a time slot, tick Gift wrap and order: the order is placed, the order page total includes the 30.00 fee, and the text you typed shows nowhere (the values are not stored with the order).
7. Hook isolation: copy `tests/fixtures/extension-root/extensions/throwing-hooks` to `extensions/throwing-hooks` and switch the feature `throwing_hooks` on. Open `/demo/shop` and `/demo/admin` (signed in): both load normally, the header has the items "Before" and "After", and no error text shows. Open `storage/logs/app.log`: one line per page load, "Hook callback skipped: navigation.shop (throwing-hooks) RuntimeException: fixture callback exploded", and no stack trace.
8. Remove both folders from `extensions/`, switch both features off, and reload: the checkout form and the header are back to normal.

## Batch 8.3b POS receipt lines: the tests that check it

Written and verified in the sandbox; owner check pending. PHPUnit 11 (Linux, PHP 8.5.13, PostgreSQL 18.7): 972 tests, 39154 assertions, plain OK (928 before this batch); Node 265 passing (254 before). Only `pos.receipt.lines` was built; `pos.line.fields` and `pos.tender.types` are not provided (see `docs/extensions.md`, "Not provided yet"). Nothing changed in the sale API, the offline queue, the database or a migration.

- `tests/Unit/PosReceiptLineServiceTest.php` (30 tests): 23 kinds of bad line (not an object, no or blank or non-string text, 121 characters including multibyte, line break, carriage return, tab, a NUL inside the text, an escape character, bad UTF-8, a tag, a script, a closing tag, a comment, a variant that is not in the snapshot, a variant id that is not a uuid, a number or a list) are each dropped and reported while the good lines stay; the limit is 120 characters, not bytes; at most 3 lines per variant and 3 under the totals; repeats are kept once; unknown keys cannot smuggle anything; nothing valid gives no key at all; with no callback registered the database is never touched.
- `tests/Database/PosReceiptLinesSnapshotTest.php` (12 tests, test-only extension `tests/fixtures/extension-root/extensions/pos-warranty`, which reads the extension-owned attribute `ext_warranty_months`): with no extension the snapshot has exactly its old keys; a hook that returns nothing valid adds no key and keeps the `etag`; the extension adds a line under each warranty product and one under the totals (a product without a warranty gets none); `variants` goes out as a JSON object; the `etag` changes when the warranty data changes and only then; the hook receives the terminal and every variant with only the `ext_` attributes (not `wattage`); the server limits hold whatever the callback returns; an `HttpException` from a callback leaves the snapshot without lines but never breaks it; a sale uploaded and read back has the same keys with and without the extension and holds no warranty text; through the real `GET /pos/terminals/{id}/snapshot` route a throwing callback and a wrong-type callback are each skipped and logged once and the terminal still gets 200 with the good lines; at most five bad lines are logged plus one closing count.
- `tests/js/pos-receipt-lines.test.js` (11 tests): the same line rules in the terminal (tags, control characters, 120 characters counted in code points, at most 3, no repeats); a damaged snapshot value gives no lines; without `receipt_lines` the sale and the receipt data are deep-equal to what they were and carry no extra key; a warranty line is under its own product's line only (also for two lines of one product) and the footer line once; a hostile line never reaches the receipt; a sale made offline stores a receipt equal to the printed one with its lines, and it is unchanged after the sync (the reprint); the request body uploaded for a sale is byte for byte the same with and without lines; a receipt shows the lines of the snapshot held when the sale was saved and an earlier receipt never changes; none of the modules uses `innerHTML` or similar.
- Break-it proofs run (each file backed up, broken, restored from the backup, hash checked, tests rerun green): (1) the server no longer adds `receipt_lines` to the snapshot: first failing `PosReceiptLinesSnapshotTest::testTheSnapshotRouteAnswers200WithTheLinesAndWithoutThemWhenNothingIsRegistered` "ErrorException: Undefined array key \"receipt_lines\""; (2) the length and plain-text checks removed from `PosReceiptLineService::normalize`: first failing `PosReceiptLineServiceTest::testALineThatBreaksARuleIsDroppedAndReportedAndTheGoodOnesStay with data set "121 characters"` "Failed asserting that two arrays are identical."; (3) the terminal no longer copies the lines onto the receipt data (`receiptdata.js`): first failing `not ok 5 - a warranty line prints under the sale line of its product only, and the footer line once` (AssertionError); (4) `receipt_lines` added even when nothing is registered: first failing `PosReceiptLinesSnapshotTest::testWithNoExtensionTheSnapshotHasExactlyTheKeysItAlwaysHad` "Failed asserting that two arrays are identical."
- Not covered by an automated test: the DOM part of `receipt.js` (the notes under each line and the list under the totals), and a real print. In the sandbox the real `receipt.js` was run once through `jsdom` outside the repository (not a browser) against the real receipt template markup: with no lines its output is byte for byte the old renderer's; with lines the notes sit under the right sale line, the list sits before the footer line (and at the end of a template that has none), and text such as `<img onerror>` is shown as text and creates no element. The hand-check below covers a browser and a printer.

## Browser hand-check, Batch 8.3b POS receipt lines

Use a copy of the demo organization. The fixture adds text to receipts and must be removed afterwards. You need a terminal that can sell and a product you can edit.

1. Nothing changes without an extension: sell any product on the POS (online) and print or view the receipt. It is as before. Note its lines.
2. Set up the warranty: copy `tests/fixtures/extension-root/extensions/pos-warranty` to `extensions/pos-warranty` and switch the feature `pos_warranty` on for `demo` (the "On" command of `docs/extension-guide.md` section 6). The fixture reads the product attribute `ext_warranty_months` as a whole number; set it on one product (for example 12) in the database (`UPDATE products SET attributes = attributes || '{"ext_warranty_months": 12}' WHERE slug = '...'`), because the fixture has no Admin tab. Leave another product without it.
3. Online sale: on the POS press "Refresh prices and stock", then sell the warranty product and the other product together and pay. On the receipt the warranty product's line has "Warranty: 12 months" under it in smaller text, the other line has nothing, and one line "Keep this receipt for warranty claims." sits under the totals, above "Thank you for your purchase." Print it (or use the browser's print preview at 80 mm): the same lines print. Nothing runs over the edge at 360 pixels.
4. Offline sale: turn the network off in the browser (developer tools, "Offline"), leave the POS open, and sell the same two products. The receipt shows the same lines. Turn the network back on and let the sale send.
5. Reprint: open the receipts screen and reprint both sales, once while offline and once after the offline sale has been sent. Each reprint shows exactly the lines of the first print.
6. An older snapshot: change the warranty of the product to 24 in the database. Without refreshing, sell it again: the receipt still says 12 months (the terminal holds the old snapshot). Press "Refresh prices and stock" and sell again: it says 24 months. The two earlier receipts still say 12.
7. The log: open `storage/logs/app.log`. After the steps above there is no line containing "Hook value problem: pos.receipt.lines" or "Hook callback skipped: pos.receipt.lines" (the fixture's lines are all valid; the limits are covered by the automated tests).
8. Remove `extensions/pos-warranty`, switch `pos_warranty` off, remove the attribute (`UPDATE products SET attributes = attributes - 'ext_warranty_months'`), press "Refresh prices and stock" and sell once more: the receipt is as in step 1.

## Batch SA.1a Super Admin foundation, sign-in and shell: the tests that check it

Written and verified locally (PHP 8.5.12, PHPUnit 11.5.58, PostgreSQL 18, Node v20.16.0); owner browser check pending. Baseline before SA.1a: 383 unit (30,610 assertions, 1 Windows symlink skip) + 589 database (8,542 assertions) = 972 tests, 39,152 assertions; Node 265 passing. Final: 410 unit (31,136 assertions, 1 Windows symlink skip) + 621 database (`OK (621 tests, 8928 assertions)`) = 1,031 tests, 40,064 assertions; Node 265 passing. No migration, no grant, no change to `Modules.php`, and no organization database is opened.

- `tests/Unit/SuperAdminFoundationTest.php` (27 tests): exact nine `/superadmin` routes, only `POST /superadmin/sign-in` and `POST /superadmin/sign-out` as non-GET routes (both with `CsrfMiddleware` and `SessionMiddleware('staff')`), every page route carries `RequireGroupMiddleware` and never `TenantMiddleware`, `/superadmin` registered before `/{org}` and the `/{org}` regex excludes `superadmin`; 19 `#[DataProvider]` cases for `SuperAdminRedirect::safeNext()` (valid `/superadmin` paths vs external hosts, protocol-relative, encoded slashes/backslashes/dot segments, sign-in/sign-out loops, prefix lookalikes); `SuperAdminNavigationService` returns all six links in approved order with `aria-current` for `super_admin` and `group_viewer`, returns empty for non-group/inactive/unknown roles, and throws 403 from `forPage()` when unauthorized or for unknown modules; `SuperAdminView` and `SuperAdminAssetUrls` escape output and reject traversal; `AssetPublisher` publishes `templates/superadmin/assets/` to `public/assets/superadmin/` and cleans stale files; published files match sources, CSS uses tokens only (no raw hex/rgb/hsl), JS has no `innerHTML`, and `NoExternalHostsTest::scan()` finds zero external hosts.
- `tests/Database/SuperAdminBatch1aTest.php` (32 tests through real `App` + `Router` + `core/routes.php` + middleware, with `$orgConnection = null`): access matrix across all six pages (`super_admin` 200 with badge and no "View only" banner; `group_viewer` 200 with `Group Viewer` badge and "View only" banner; organization `admin`, `manager`, `staff` and `cashier` 403; guest redirected to `/superadmin/sign-in?next=...`; signed-in customer refused even if customer id is placed in staff session); sign-in page has labels, CSRF, no forgot-password/register links, and redirects already-signed-in group users; wrong password, organization-only staff (even with valid password), inactive group user, pending group user, unknown email and customer email all return 401 with `AuthService::INVALID_MESSAGE` and never echo passwords; lockout returns 429 with `AuthService::LOCKED_MESSAGE` and `Retry-After`; successful sign-in regenerates session id, rotates CSRF and honors safe `next`; `GET /superadmin/sign-out` answers 405, missing/wrong CSRF on sign-in or sign-out answers 403 without ending the session, valid `POST /superadmin/sign-out` ends the session; unknown `/superadmin/...` paths (`/superadmin/admin`, `/superadmin/shop`, etc.) answer 404 directly and never hit organization routes; HTML in user names and failed sign-in emails is escaped, no response leaks password hashes, `connection_encrypted` or `postgresql://`, Organizations renders no "New organization" button, and the sidebar renders all six pages in order.
- Break-it proofs run (each backed up, broken, verified failing, restored from backup with matching SHA-256 hash, and rerun green):
  1. Removed group-role check in `SuperAdminAuthService`: failed `SuperAdminBatch1aTest::testAllSignInFailuresGiveOneIdenticalMessageAndNeverEchoPassword` (`Failed asserting that 302 is identical to 401.`).
  2. Removed `CsrfMiddleware` from `POST /superadmin/sign-out` in `core/routes.php`: failed `SuperAdminFoundationTest::testEverySuperAdminRouteUsesStaffSessionNeverTenantAndProtectsWritesWithCsrf` and `SuperAdminBatch1aTest::testSignInAndSignOutEnforceCsrfAndPostOnlySignOutEndsSession`.
  3. Removed `$this->e()` around `$staffName` in `templates/superadmin/layout.php`: failed `SuperAdminBatch1aTest::testMarkupInUserNameAndEmailIsEscapedAndNoSecretsAppearInAnyResponse`.
  4. Removed `$superAdminOverview` from the `/superadmin` route group's `use (...)` list in `core/routes.php`: failed `SuperAdminBatch1aTest::testSuperAdminAndGroupViewerCanOpenEveryPageWithCorrectChromeAndNoStore` (`Failed asserting that 500 is identical to 200.`).

## Browser hand-check, Batch SA.1a Super Admin foundation, sign-in and shell

Ensure you have a `super_admin` user and a `group_viewer` user in `gfh_core` (plus an organization-only staff user, e.g. in `demo`). Start the server with `php -S localhost:8000 -t public`.

1. **Guest redirect & sign-in page:** In a signed-out window, open `http://localhost:8000/superadmin/organizations`. You land on `/superadmin/sign-in?next=%2Fsuperadmin%2Forganizations`. Check the centered card, Source Serif 4 title ("GFH Super Admin"), subtitle ("Group oversight console"), labelled Email and Password fields, no "forgot password" or registration link, and visible keyboard focus when tabbing.
2. **Sign-in failures:** Try a wrong password, an unknown email, and an organization-only staff account's real credentials. All three show the same error message, keep the typed email, and clear the password.
3. **Super Admin shell:** Sign in as `super_admin`. You land on `/superadmin/organizations`. Verify the sidebar lists all six pages in order (`Overview`, `Organizations`, `Consolidated reports`, `Users and access`, `Audit log`, `System settings`) with `Organizations` highlighted, the top bar shows your name, `Super Admin` badge and `Sign out`, there is no "View only" banner, and there is no "New organization" button. Visit each of the six pages and confirm each shows its title, subtitle, and `"This page is built in a later batch."`
4. **Sign-out & Group Viewer:** Click `Sign out` (POST) and confirm you return to `/superadmin/sign-in` and cannot reload `/superadmin`. Sign in as `group_viewer`: confirm the top bar badge reads `Group Viewer` and the blue "View only" banner appears above the page header on every page.
5. **Organization staff refusal:** Sign out, sign in at `/demo/admin/login` as a `demo` Admin or Cashier, then open `/superadmin`: confirm you receive the 403 Forbidden page.
6. **Phone width (320 px) & keyboard:** Resize the browser to `320 px` wide (DevTools responsive mode). Confirm there is no horizontal scroll on `/superadmin/sign-in` or any of the six pages, the sidebar collapses behind the `Menu` button, clicking `Menu` opens the drawer and focuses the first link, `Escape` or `Close` closes it and returns focus to `Menu`, and all controls remain comfortable to tap.

## Batch SA.1b Super Admin Overview, Organizations and Audit log: the tests that check it

Written and verified on the owner's machine (PHP 8.5.12, PHPUnit 11.5.58, PostgreSQL 18, Node v20.16.0); owner browser check pending. Baseline before SA.1b: 410 unit (31,136 assertions, 1 Windows symlink skip) + 621 database (`OK (621 tests, 8928 assertions)`) = 1,031 tests, 40,064 assertions; Node 265 passing. Final: 424 unit (31,246 assertions, 1 Windows symlink skip) + 630 database (`OK (630 tests, 9147 assertions)`) = 1,054 tests, 40,393 assertions; Node 270 passing. No migration, no grant (`database/roles/03_grant_core.sql` already grants `SELECT ON ALL TABLES IN SCHEMA public` to `gfh_core_app`), no new write routes, and no organization database is opened.

- `tests/Unit/SuperAdminBatch1bUnitTest.php` (14 tests, stubs only, no SQLite): `BrandingCss::validated()` keeps only safe contrast-checked keys and drops unknown/malformed/low-contrast entries; `SuperAdminAuditQueryService::redactAndFlattenDetail()` omits `password`, `token`, `password_hash`, `secret`, `connection_string` and mixed-case/nested/list variants; values longer than 200 characters are truncated with `…`; a UTC event at `16:30` formats as `00:30` the next day in `Asia/Manila` alongside UTC; `SuperAdminOverviewService`, `SuperAdminOrganizationQueryService` and `SuperAdminAuditQueryService` all throw 403 for non-group, inactive and pending actors even when controllers are bypassed.
- `tests/Database/SuperAdminBatch1bTest.php` (9 tests / 219 assertions through real `App` + `Router` + `core/routes.php` + middleware + real PostgreSQL core DB, with a failing/counting `$orgConnectionFactory` asserted at 0 calls on every test): role matrix across `/superadmin`, `/superadmin/organizations`, `/superadmin/organizations/{slug}` and `/superadmin/audit` (`super_admin` and `group_viewer` 200 with `no-store`, org `admin`/`manager`/`staff`/`cashier` 403, guest and customer redirected to sign-in); Overview status count cards, org list with migration/template versions and detail links, and strictly the 10 newest core audit events with Audit log link; Organizations search, status filter, feature tags, `"Not connected"` freshness, no `"New organization"` button, filtered empty state (`"No organizations match"`), detail page general info, Asia/Manila timestamps, validated branding swatches/values (dropping unknown/low-contrast branding) and 404 on unknown/malformed slugs; Audit log 25/page pagination (`Showing 1 to 25 of 30`, page 2 `Showing 26 to 30 of 30`, labelled page buttons), sortable time (`aria-sort`), Asia/Manila date-range boundaries (`16:30 UTC` on Nov 26 displays as `27 Nov 2026, 00:30 Asia/Manila` and matches `from=2026-11-27&to=2026-11-27`), organization (`core` and UUID), actor (`system` and UUID), action, entity, search, and `?inspect={id}` server fallback; output escaping for `<script>` in names and detail, redaction removing `password`/`token`/`password_hash`/`secret`/`connection_string` and nested secrets, truncation of >200-char values, zero leakage of hashes/`connection_encrypted`/`postgresql://`, SQL-metacharacter and literal `%` search safety; empty states with zero organizations and zero audit events, plus reflection check that `Services` never instantiates `tenants` or `database`.
- `tests/Unit/SuperAdminFoundationTest.php` & `tests/Database/SuperAdminBatch1aTest.php` updated for the 10th route `GET /superadmin/organizations/{slug}`, published `js/audit-drawer.js`, and the three remaining placeholder pages (`reports`, `users`, `settings`).
- `tests/js/superadmin-audit-drawer.test.js` (4 tests) + `tests/js/module-marker.test.js` (+1 test covering `templates/superadmin/assets`): focus-trap index wrapping, opening via `<template>` `cloneNode(true)` + `replaceChildren`, moving focus in, Tab/Shift+Tab trapping, Escape/Close/backdrop dismissal with focus return, and zero `innerHTML`/`outerHTML`/`insertAdjacentHTML`.
- Break-it proofs run (each backed up, broken, verified failing, restored from backup with identical SHA-256 hash, and rerun green):
  1. Removed service permission gate in `SuperAdminOrganizationQueryService`: failed `SuperAdminBatch1bUnitTest::testAllThreeServicesRefuseNonGroupOrInactiveActorsEvenWhenControllersAreBypassed` (`ERRORS!`).
  2. Removed `CsrfMiddleware` from `POST /superadmin/sign-out` in `core/routes.php`: failed `SuperAdminFoundationTest::testEverySuperAdminRouteUsesStaffSessionNeverTenantAndProtectsWritesWithCsrf` (`Failed asserting that false is true.`).
  3. Removed `$this->e()` around organization name in `templates/superadmin/organization-detail.php`: failed `SuperAdminBatch1bTest::testOutputEscapingRedactionTruncationNoSecretsAndSqlSafeSearch`.
  4. Removed `$superAdminOrganizations` from the `/superadmin` route group's `use (...)` list in `core/routes.php`: failed `SuperAdminBatch1bTest::testRoleMatrixHoldsOnOverviewOrganizationsDetailAndAuditLog` (`Failed asserting that 500 is identical to 200.`).
  5. Disabled key redaction in `SuperAdminAuditQueryService::isRedactedKey()`: failed `SuperAdminBatch1bTest::testOutputEscapingRedactionTruncationNoSecretsAndSqlSafeSearch` (`/superadmin/audit leaked postgresql://`).

## Browser hand-check, Batch SA.1b Overview, Organizations and Audit log

Start the server (`php -S localhost:8000 -t public`) and sign in at `/superadmin/sign-in` as a `super_admin` (then repeat a quick pass as `group_viewer` to confirm the "View only" banner stays visible).

1. **Overview (`/superadmin`):** Confirm the subtitle shows the exact count of registered organizations, the four KPI cards (Organizations total, Active, Suspended, Archived) show matching numbers with no sales figures or charts, the Organizations table lists each org with status badge, migration/template versions and a working link to its detail page, and "Recent system activity" lists up to 10 events with Asia/Manila times and a working "View audit log" link.
2. **Organizations list (`/superadmin/organizations`):** Confirm there is no "New organization" button. Filter by search (name or slug) and by Status (Active, Suspended, Archived); confirm matching rows show feature tags, versions and `"Not connected"`. Search for a nonexistent string and confirm the `"No organizations match"` empty state appears with a working `Reset` button.
3. **Organization detail (`/superadmin/organizations/{slug}`):** Click an organization from Overview or Organizations. Confirm the sidebar still highlights `Organizations`, the read-only banner is shown, "General information" lists name, short name, slug (monospace), status badge, template and migration versions, created/updated times in Asia/Manila, enabled feature tags, and validated branding swatches/values (or the default-branding note), with no connection string or host anywhere. Visit `/superadmin/organizations/no-such-org` and confirm the standard 404 page renders.
4. **Audit log (`/superadmin/audit`):** Filter by search, date range (`From`/`To`), Organization (try `Core group`), Action, Actor (try `System`) and Entity, and confirm `Reset` clears all filters. Click the `Time` header to toggle newest-first (`↓`) and oldest-first (`↑`) and confirm times carry the `Asia/Manila` label. If more than 25 events exist, step through pages and confirm `Showing x to y of z` and labelled page buttons work.
5. **Inspect drawer & keyboard focus:** Click `Inspect` on an audit row. Confirm the `"Audit Event"` drawer opens with summary, Asia/Manila and UTC times, metadata, and key/value detail pairs (no sensitive keys). Verify focus moves into the drawer, `Tab` and `Shift+Tab` stay inside the drawer, and `Escape`, `Close`, or clicking the backdrop closes it and returns focus to the triggering `Inspect` control.
6. **Phone width (`320 px`):** In DevTools responsive mode at `320 px` wide, check `/superadmin`, `/superadmin/organizations`, `/superadmin/organizations/{slug}`, and `/superadmin/audit` (including opening the Inspect drawer). Confirm KPI cards and filter fields stack cleanly, tables scroll only inside `.table-wrap` without page-level horizontal overflow, the Inspect drawer uses the full width, and all controls stay comfortably tappable.

## Batch SA.2a Super Admin Users and Access: the tests that check it

Written and verified on the owner's machine (PHP 8.5.12, PHPUnit 11.5.58, PostgreSQL 18, Node v20.16.0); owner browser check pending. Baseline before SA.2a: 424 unit (31,246 assertions, 1 Windows symlink skip) + 630 database (`OK (630 tests, 9147 assertions)`) = 1,054 tests, 40,393 assertions; Node 270 passing. Final: 428 unit (31,335 assertions, 1 Windows symlink skip) + 637 database (`OK (637 tests, 9525 assertions)`) = 1,065 tests, 40,860 assertions; Node 270 passing. No migration, no grant (`database/roles/03_grant_core.sql` already grants `gfh_core_app` all needed privileges on `users`, `memberships`, `organizations`, `password_reset_tokens`, and `audit_log`), and no organization database is opened.

- `tests/Unit/SuperAdminBatch2aUnitTest.php` (4 tests, stubs only, no SQLite): `SuperAdminUserQueryService` (`list`, `detail`, `organizationOptions`) and `SuperAdminUserService` (all 7 write methods) throw 403 for Group Viewer (writes), org staff, inactive, and pending actors even when controllers are bypassed; `SuperAdminUserQueryService::presentUser()` whitelists safe fields, strips `password_hash`/`token_hash`/`connection_encrypted`, formats `Asia/Manila` times (`Never` when null), and keeps account status separate from membership statuses; malformed UUIDs return 404.
- `tests/Database/SuperAdminBatch2aTest.php` (7 tests / 378 assertions through real `App` + `Router` + `core/routes.php` + middleware + PostgreSQL core DB, with failing/counting `$orgConnectionFactory` asserted at 0 calls on every test):
  - Role matrix across `/superadmin/users`, `/users/{id}`, `/users/new-staff`, `/users/new-group` and all 7 POST routes (Super Admin allowed; Group Viewer 200 read-only on list/detail with zero action forms and 403 on create pages and every POST; org `admin`/`manager`/`staff`/`cashier` 403; guest and customer redirected to sign-in; refused requests write no audit entries).
  - CSRF enforcement on all 7 POST routes (missing, empty, or wrong `_csrf` returns 403 and changes nothing).
  - Query service: search (`q` over name/email, literal `%` safe), `account_type`, `organization` (UUID and `none`), `role`, combined `organization` + `role`, `status`, sorting (`name`, `-name`, `last_login`, `-last_login`), 25/page pagination (`Showing 1 to 25 of 30` / `Showing 26 to 30 of 30`), grouped memberships, zero-membership accounts, empty state `"No accounts match"`, and zero hashes/tokens in any result.
  - Super Admin actions: create staff (without password -> `pending`; with password -> `active` and authenticates), create group (`super_admin`/`group_viewer`), add membership, change role, deactivate and reactivate membership (confirming separate account vs membership status on multi-org users), audit entries (`user.created`, `membership.added`, `membership.role_changed`, `membership.deactivated`, `membership.reactivated`), and inline error + input preservation (never echoing passwords) for duplicate emails (422/409) and invalid roles (422).
  - Last-active-Admin rule (tested directly on `AccountService` and through HTTP routes): deactivating or demoting the last active Admin is refused (422 + `"last active Admin"` message) even if pending or inactive Admins exist; keeping `'admin'` succeeds; once another active Admin exists, demotion/deactivation succeeds and protects the remaining Admin; `AccountServiceTest` and `AdminBatch54bTest` stay green.
  - One-time reset link: refused (422) for group-only accounts with 0 memberships; for accounts with ≥ 1 membership, renders once on POST response with `Cache-Control: no-store` and `"GFH sends no email"`, works once via `PasswordResetService::consume()`, and never appears in any subsequent GET response, `audit_log`, `password_reset_tokens`, or `storage/logs/app.log`.
  - Output safety: `<script>` and quotes in names/emails/org names are escaped; no password hash, token, `connection_encrypted`, or `postgresql://` leaks; unknown/malformed IDs return 404; `Services` never instantiates `tenants` or `database`.
- `tests/Unit/SuperAdminFoundationTest.php` & `tests/Database/SuperAdminBatch1aTest.php` updated for the 10 new `/superadmin/users/...` routes (7 CSRF-protected POSTs, 3 GETs) and `/superadmin/users` no longer being a placeholder.
- Break-it proofs run (each backed up outside the workspace, broken, verified failing, restored from backup with matching SHA-256 hash, and rerun green):
  1. Removed service permission check in `SuperAdminUserService::createStaffAccount`: failed `SuperAdminBatch2aUnitTest::testWriteServiceRefusesGroupViewerAndUnauthorizedActorsOnEveryWriteMethod` (`Error: PDO object is uninitialized`).
  2. Removed `$csrf` from `$groupWrite` in `core/routes.php`: failed `SuperAdminFoundationTest::testEverySuperAdminRouteUsesStaffSessionNeverTenantAndProtectsWritesWithCsrf` (`POST /superadmin/users/staff must carry CsrfMiddleware`).
  3. Removed `assertNotLastActiveAdmin` call in `AccountService::deactivate`: failed `SuperAdminBatch2aTest::testLastActiveAdminCannotBeDeactivatedOrDemotedUntilAnotherActiveAdminExists` (`Expected an HttpException with status 422, but nothing was thrown.`).
  4. Removed `$this->e()` around `$account['full_name']` in `templates/superadmin/user-detail.php`: failed `SuperAdminBatch2aTest::testOutputEscapesMarkupHidesSecretsReturns404ForUnknownIdsAndNeverOpensOrgDb` (`Failed asserting that ... does not contain "<script>alert("`).
  5. Removed `$superAdminUsers` from `/superadmin` route group `use (...)` in `core/routes.php`: failed `SuperAdminBatch2aTest::testRoleMatrixAcrossEveryUsersPageAndActionRoute` (`Failed asserting that 500 is identical to 200.`).

## Browser hand-check, Batch SA.2a Super Admin Users and Access

Start the server (`php -S localhost:8000 -t public`) and sign in at `/superadmin/sign-in` as a `super_admin` (then repeat steps 1, 2 and 7 as `group_viewer`).

1. **Directory & filters (`/superadmin/users`):** Confirm the title ("Users and Access"), subtitle, `Create staff account` and `Create group account` buttons (absent for Group Viewer), and all five filters (Search, Account type, Organization membership including `None`, Organization role, Account status) plus `Reset`. Click `Name and email` and `Last sign-in` headers to toggle sort direction (`↑`/`↓`). Search a nonexistent name and confirm `"No accounts match"` appears with `Reset`.
2. **Separate statuses & detail page (`/superadmin/users/{id}`):** Open an account that belongs to an organization. Confirm **Account status** and each row's **Membership status** are shown as separate badges, timestamps show `Asia/Manila` (or `Never`), and Group Viewer sees the "View only" banner with zero action forms.
3. **Create staff & group accounts:** Click `Create staff account`, submit invalid email/name first to confirm inline errors preserve typed fields and clear the password, then create a pending staff account (no password) and verify it lands on its detail page with status `Pending`. Click `Create group account`, test duplicate email (inline error, input preserved), then create a `Group Viewer` account.
4. **Memberships & role changes:** On an account detail page, use **Add organization membership** to assign another organization, change a role with `Save role`, deactivate one membership (confirming a multi-org user keeps Account status `Active` while that membership shows `Inactive`), and reactivate it.
5. **Last active Admin rule:** On an organization with only one active Admin, try to change that Admin's role or click `Deactivate`. Confirm the inline error (`"This person is the last active Admin of this organization..."`) appears and nothing changes. Add a second active Admin and confirm changing/deactivating the first Admin now works.
6. **One-time reset link:** On an account with at least one membership, click `Generate password reset link`. Confirm the one-time URL renders once with the `"GFH sends no email"` note and Asia/Manila expiry; navigate back to the detail page and `/superadmin/audit` to confirm the token never appears again. Confirm a group-only account (no memberships) shows no reset-link form.
7. **Phone width (`320 px`) & keyboard:** In DevTools responsive mode at `320 px` wide, check `/superadmin/users`, `/superadmin/users/{id}`, `/superadmin/users/new-staff`, `/superadmin/users/new-group`, and the reset-link page. Confirm filter fields and forms stack cleanly, tables scroll only inside `.table-wrap`, focus rings are visible when tabbing, and all buttons/selects stay comfortably tappable (≥ 44 px).

## Batch SA.2b Super Admin System Settings (role permissions editor): the tests that check it

Written and verified on the owner's machine (PHP 8.5.12, PHPUnit 11.5.58, PostgreSQL 18, Node v20.16.0); owner browser check pending. Baseline before SA.2b: 428 unit (31,335 assertions, 1 Windows symlink skip) + 637 database (`OK (637 tests, 9525 assertions)`) = 1,065 tests, 40,860 assertions; Node 270 passing. Final: 447 unit (31,438 assertions, 1 Windows symlink skip) + 643 database (`OK (643 tests, 9714 assertions)`) = 1,090 tests, 41,152 assertions; Node 273 passing. No migration (`organization_role_permissions` already carries `PRIMARY KEY (organization_id, role, module)`). New grant in `database/roles/03_grant_core.sql` (`GRANT INSERT, UPDATE, DELETE ON organization_role_permissions TO gfh_core_app;`) applied to `gfh_core_test`; the owner must run `03_grant_core.sql` once on `gfh_core`. No organization database is opened.

- `tests/Unit/SuperAdminBatch2bUnitTest.php` (19 tests, stubs only, no SQLite): `SuperAdminPermissionService` refuses unauthorized/inactive/pending actors on `viewMatrix`, `saveRole` and `resetRole`, and refuses `group_viewer` on both writes even when controllers are bypassed; `#[DataProvider]` checks refuse locked `admin` and unknown roles on both save and reset (422); `#[DataProvider]` checks on `validateModuleFlags()` refuse edit-without-view, delete-without-edit, delete-without-view-or-edit, unknown module keys, group module keys, unknown action keys, invalid flag values and non-array payloads (422, naming the module), and accept valid hierarchies; malformed organization UUIDs return 404 before PDO access; `database/roles/03_grant_core.sql` grants `INSERT, UPDATE, DELETE` only on `organization_role_permissions` and never on `role_permission_defaults`.
- `tests/Database/SuperAdminBatch2bTest.php` (6 tests / 189 assertions through real `App` + `Router` + `core/routes.php` + middleware + PostgreSQL core DB, with failing/counting `$orgConnectionFactory` asserted at 0 calls on every test):
  - Role matrix & CSRF: Super Admin gets read-only defaults on `/superadmin/settings` and editable checkboxes + separate Save/Reset forms (Manager/Staff/Cashier) + read-only `Locked` Admin card on `?scope={orgId}`; Group Viewer sees read-only tables with zero checkboxes/buttons/forms and receives 403 on both POST routes; org `admin`/`manager`/`staff`/`cashier` receive 403; guest and customer redirect to sign-in; missing/empty/wrong `_csrf` returns 403 and writes nothing.
  - Guard rules & transaction atomicity: crafted POSTs saving or resetting `admin` (422), unknown/malformed org (404), unknown role (422), unknown module (422), and edit-without-view / delete-without-edit (422 naming each offending module) leave `organization_role_permissions`, `role_permission_defaults` and `audit_log` untouched; a simulated mid-transaction `audit_log` insert failure proves `Database::transaction()` rolls back overrides completely.
  - Save then read, org isolation, reset & Source badges: saving Staff overrides on Org A updates a fresh `PermissionService` immediately on the next request while Org B Staff and Org A Manager remain on defaults; `Source` renders `Override` on overridden modules and `Default` on default modules; `Reset to default` deletes all override rows for that `(org, role)` and restores defaults in a fresh `PermissionService`.
  - Core audit log: save and reset each write one entry (`permissions.updated`, `permissions.reset`) with organization, role, old and new flags across all seven modules, and no secrets.
  - Output safety & grants: `<script>` in organization names is escaped; no secrets or hashes leak; `Services` never instantiates `tenants` or `database`; PostgreSQL `has_table_privilege` confirms `gfh_core_app` holds `SELECT, INSERT, UPDATE, DELETE` on `organization_role_permissions` and no write privileges on `role_permission_defaults` in `gfh_core_test`.
- `tests/js/superadmin-permissions-matrix.test.js` (3 tests): `reconcileModuleFlags()` enforces view ← edit ← delete in both directions; `initPermissionsMatrix()` synchronizes checkboxes on `change` events; `permissions-matrix.js` contains zero `innerHTML`/`outerHTML`/`insertAdjacentHTML`.
- `tests/Unit/SuperAdminFoundationTest.php` & `tests/Database/SuperAdminBatch1aTest.php` updated for the two new CSRF-protected POST routes, published `js/permissions-matrix.js`, and `/superadmin/settings` no longer being a placeholder.
- Break-it proofs run (each backed up outside the workspace, broken, verified failing, restored from backup with matching SHA-256 hash, and rerun green):
  1. Emptied `SuperAdminPermissionService::LOCKED_ROLES`: failed `SuperAdminBatch2bUnitTest::testSaveAndResetRefuseAdminAndUnknownRoles` (`Failed asserting that 'Unknown or non-editable role "admin".' contains "locked"`).
  2. Removed `$this->permissions->assert($actor, null, 'system_settings', 'edit')` in `SuperAdminPermissionService::saveRole`: failed `SuperAdminBatch2bUnitTest::testServiceRefusesUnauthorizedActorsEvenWhenControllersAreBypassed` (`Error: PDO object is uninitialized`).
  3. Replaced `$groupWrite` with `$groupPage` (dropping `CsrfMiddleware`) on `POST /superadmin/settings/permissions/{orgId}/{role}` in `core/routes.php`: failed `SuperAdminFoundationTest::testEverySuperAdminRouteUsesStaffSessionNeverTenantAndProtectsWritesWithCsrf` (`Failed asserting that false is true.`).
  4. Removed `$superAdminSettings` from the `/superadmin` route group's `use (...)` list in `core/routes.php`: failed `SuperAdminBatch2bTest::testRoleMatrixAndCsrfOnSettingsAndPermissionWriteRoutes` (`Failed asserting that 500 is identical to 200.`).
  5. Removed `$this->e()` around `$organization['name']` in `templates/superadmin/settings.php`: failed `SuperAdminBatch2bTest::testOutputEscapesMarkupHidesSecretsNeverOpensOrgDbAndVerifiesCoreAppGrants`.

## Browser hand-check, Batch SA.2b Super Admin System Settings (role permissions)

First apply the updated core grant once on your real `gfh_core` database (`psql -h localhost -U postgres -d gfh_core -f database/roles/03_grant_core.sql`), start the server (`php -S localhost:8000 -t public`), and sign in at `/superadmin/sign-in` as a `super_admin` (then repeat steps 1, 2 and 6 as `group_viewer`).

1. **Group defaults reference (`/superadmin/settings`):** Confirm the page title ("System Settings"), section heading ("Organization role-permission matrix"), scope selector defaulting to `Group defaults (read-only reference)`, all four role cards (`Admin`, `Manager`, `Staff`, `Cashier`) across all seven modules (`dashboard` through `pos`), read-only `Yes`/`No` values, `Default` badges, `Locked` badge on `Admin`, and zero checkboxes or Save/Reset buttons.
2. **Organization scope & Admin lock:** Choose an organization (e.g. `demo`) in `Scope` and click `Show permissions`. Confirm `Admin` stays read-only with its `Locked` badge and note (no checkboxes or buttons), while `Manager`, `Staff`, and `Cashier` show checkboxes, a `Save <Role> permissions` button, and a `Reset to default` button. As `group_viewer` on the same organization scope, confirm the "View only" banner shows and all four role tables remain read-only with zero checkboxes or buttons.
3. **Checkbox consistency (JS on & JS off):** On `Staff`, tick `Delete` on `Products` and confirm `View` and `Edit` tick automatically; untick `View` and confirm `Edit` and `Delete` clear; untick `Edit` when `Delete` is ticked and confirm `Delete` clears while `View` stays ticked. Temporarily disable JavaScript in DevTools, tick `Edit` without `View` on `Products`, and submit: confirm the server returns an inline error naming `Products` and writes nothing.
4. **Save, live effect & Source badges:** Re-enable JavaScript, grant `Products` View + Edit to `Staff` for `demo`, and click `Save Staff permissions`. Confirm the green confirmation banner, `1 module overridden`, `Override` badge on `Products`, and `Default` on the other six modules. Open `/superadmin/audit` and inspect the new `permissions.updated` event (confirm old and new flags and no secrets). Sign in as a `demo` `Staff` user in another browser/incognito window and confirm Products editing is now allowed.
5. **Reset to default:** Back as `super_admin` on `demo`, click `Reset to default` on `Staff`. Confirm the confirmation banner, all seven `Staff` modules return to `Default`, a `permissions.reset` audit event appears in `/superadmin/audit`, and the `demo` `Staff` user loses Products editing on reload.
6. **Phone width (`320 px`) & keyboard:** In DevTools responsive mode at `320 px` wide, check `/superadmin/settings` on both Group defaults and an organization scope. Confirm the scope selector stacks cleanly, each role table scrolls only inside `.table-wrap` without page-level horizontal overflow, every checkbox and button is comfortable to tap (≥ 44 px), and keyboard focus rings remain visible when tabbing through checkboxes and buttons.

## Batch SA.3a-1 Super Admin reader connection plumbing: the tests that check it

Status: written, not run: owner check pending (no PHP, PHPUnit, or PostgreSQL available in the builder environment). Core migration `database/core/migrations/0003_org_reader_connection.sql` adds `organizations.reader_connection_encrypted text NULL`. No grant edit (`03_grant_core.sql` already grants `SELECT ON ALL TABLES IN SCHEMA public` to `gfh_core_app`). No page, route, or asset changes.

- `tests/Unit/SuperAdminBatch3a1UnitTest.php` (not run — no PHP available):
  - `#[DataProvider]` checks on `OrganizationReaderFactory::isAllowedReaderUser()` / `assertAllowedReaderUser()` accepting `gfh_reader` and `gfh_reader.<suffix>` and refusing `gfh_app`, `gfh_migrator`, `gfh_core_app`, `postgres`, `gfh_reader.`, `gfh_reader_extra`, uppercase, and empty strings.
  - `SecretBox` + base64 ciphertext round-trip, wrong `APP_KEY` refusal, and invalid base64 refusal.
  - `OrganizationContractReader` states: `not_connected`, `unreachable` (connect failure + decrypt failure, label `"Unreachable or paused"`, safe log containing only exception class and org slug with zero host/password/DSN/ciphertext), `contract_mismatch` (stubbed `contract_version = 2`), and `ok` across all five views (`contractInfo`, `kpis`, `orderStageCounts`, `alerts`, `measures`).
  - Per-request memoization (connector and each view query run at most once per organization per request, including for unreachable orgs).
  - Existing organization repositories never select `reader_connection_encrypted` or `SELECT * FROM organizations`.
- `tests/Database/SuperAdminBatch3a1Test.php` (not run — no PHP available):
  - Migration 0003 column check (`text`, nullable), `gfh_core_app` `SELECT` yes / `UPDATE` no privilege check, and repository isolation.
  - `SetOrgReaderCommand` (`bin/set-org-reader.php`): refuses `--url=...` argument, non-reader usernames, and invalid URLs without leaking secrets; `--no-test` stores encrypted ciphertext that decrypts back and writes `organization.reader_set` audit entry (actor none, safe `user@host:port/database` label, no password/ciphertext); `--clear` removes it and writes `organization.reader_cleared`; CLI output never contains URL, host, password, or ciphertext.
  - Reader states against core DB: `not_connected`, `unreachable` against a closed local port (verifying 2-second timeout bound, `"Unreachable or paused"` label, memoization, and safe log line), `contract_mismatch` (stubbed), and `Services` registration never touching the app connection.
  - Live `gfh_reader` against `gfh_org_test` (requires `GFH_TEST_READER_URL` and `04_grant_org.sql` on `gfh_org_test`): CLI live check passes `contract_version = 1`; `OrganizationContractReader` returns `ok` on all five `org_contract` views with single-connection memoization; `SHOW default_transaction_read_only = on`, `SHOW statement_timeout = 5s`, `INSERT`/`UPDATE` fail, and `SELECT` on `public.products` and `public.schema_migrations` fails.

## Owner hand-check, Batch SA.3a-1 Super Admin reader connection

No Super Admin pages change in this batch; verify the migration, CLI, and `/superadmin/audit` in a browser after running the test suite:

1. Run `php bin/migrate.php --core` on `gfh_core` and confirm `0003_org_reader_connection.sql` applies cleanly.
2. Run `psql -h localhost -U postgres -d gfh_org_demo -f database/roles/04_grant_org.sql` if not already applied, then set `GFH_READER_URL` to `demo`'s `gfh_reader` URL and run `php bin/set-org-reader.php --org=demo`. Confirm it reports `passed (contract version 1)` and `Saved encrypted reader connection` without printing the URL, host, password, or ciphertext.
3. Try running `php bin/set-org-reader.php --org=demo --no-test` with a `gfh_app` URL in `GFH_READER_URL` and confirm it refuses with exit code 1 and prints no secret.
4. Sign in at `/superadmin/sign-in` as `super_admin`, open `/superadmin/audit`, and inspect the `organization.reader_set` event: confirm Actor is `System`, the detail shows `slug` and `reader` (`gfh_reader@host:port/database` with no password), and `/superadmin/organizations` and `/superadmin/organizations/demo` still render normally with zero secrets.

## Batch SA.3a-2 Super Admin organization health pages: the tests that check it

Status: written, not run: owner check pending (no PHP, PHPUnit, or PostgreSQL available in the builder environment). No migration, no grant edit, no new route, no change to the reader service, and no new JavaScript. Owner must run `php bin/publish-assets.php` to publish `templates/superadmin/assets/css/app.css`.

- `tests/Unit/SuperAdminBatch3a2UnitTest.php` (not run — no PHP available):
  - `SuperAdminOrganizationQueryService::presentFreshness()` and state/group/severity/numeric formatting: `ok` formats `as_of` in `Asia/Manila` (including UTC 16:30 -> next day 00:30), non-ok states map to `"Not connected"`, `"Unreachable or paused"`, and `"Contract mismatch"` with distinct tones.
  - `SuperAdminOrganizationQueryService::list()` and `detail()` refuse non-group, inactive, and pending actors (403) before contacting the reader; unknown/malformed slugs return 404 without contacting the reader.
  - When `contractInfo()` is non-ok (`not_connected`, `unreachable`, `contract_mismatch`), `detail()` returns the top notice and never queries `kpis`, `order_stage_counts`, `measures`, or `alerts`.
  - Alert grouping orders `critical` before `warning` before other severities and preserves counts; numeric strings format without floats.
  - `templates/superadmin/assets/css/app.css` stays token-only (no raw hex, `rgb()`, or `hsl()`).
- `tests/Database/SuperAdminBatch3a2Test.php` (not run — no PHP available):
  - Isolation across multiple organizations (connected, unreachable, contract mismatch, and not connected): `/superadmin/organizations` and `/superadmin/organizations/{slug}` both return HTTP 200, show the right freshness/notice for broken organizations, and show live data for connected ones.
  - Every non-ok state (`not_connected`, `unreachable`, `contract_mismatch`) renders its single top notice while keeping registry facts; `ok` renders Contract health, KPIs, Order progress, Extension measures, and Active alerts (grouped by severity) both with populated rows and with each empty state (`No active alerts`, `No order-stage rows yet`, `No extension measures`).
  - Output escaping holds for hostile `<script>` / quote payloads in alert messages, measure labels/units, and stage labels.
  - Zero connection strings, hosts, passwords, or ciphertexts appear in any HTTP response or application log; role matrix holds (`super_admin` and `group_viewer` see the same read-only pages, org roles get 403, guests/customers redirect to sign-in).
  - Each organization is contacted at most once per request on both the list and detail pages; no write SQL (`INSERT`, `UPDATE`, `DELETE`, `DROP`, `ALTER`, `TRUNCATE`) is ever prepared or executed on an organization database, and the app connection factory is never called.

## Browser hand-check, Batch SA.3a-2 Super Admin organization health pages

First run `php bin/publish-assets.php`, start the server (`php -S localhost:8000 -t public`), and sign in at `/superadmin/sign-in` as a `super_admin` (then repeat a quick pass as `group_viewer` to confirm the "View only" banner stays visible and the same read-only health data renders).

1. **Organizations list (`/superadmin/organizations`):** With `demo` connected via `php bin/set-org-reader.php --org=demo` (and optionally a second organization with no reader URL or an unreachable URL), confirm `demo`'s **Data freshness** cell shows a timestamp in `Asia/Manila` while an unconnected org shows the `Not connected` badge (and an unreachable one shows `Unreachable or paused`) without breaking the page.
2. **Connected organization detail (`/superadmin/organizations/demo`):** Open `demo`. Confirm **General information** still renders at the top, followed by:
   - **Contract health**: `Connected` badge, contract version `v1`, organization migration version (e.g. `v7`), and refreshed time in `Asia/Manila`.
   - **KPIs**: operational KPI cards with `Current snapshot, not filtered by the period.` and `As of ... Asia/Manila` (no sales figures or charts).
   - **Order progress**: table showing each organization-defined stage label next to its `Mapped group` badge (`Open`, `In progress`, `Complete`) and order count.
   - **Extension measures**: table of extension measures or the `No extension measures` empty state.
   - **Active alerts**: alerts grouped by severity (`Critical` before `Warning`) or the `No active alerts` empty state.
3. **Unconnected / unreachable organization detail:** Open an organization whose reader URL is cleared (or temporarily run `php bin/set-org-reader.php --org=demo --clear` and reload). Confirm one top notice (`Not connected` or `Unreachable or paused`) appears above **General information**, all registry metadata stays visible, and no health cards or secret details appear. Restore `demo`'s reader URL afterwards.
4. **Phone width (`320 px`) & keyboard:** In DevTools responsive mode at `320 px` wide, check `/superadmin/organizations` and `/superadmin/organizations/demo`. Confirm KPI cards and alert cards stack cleanly, tables scroll only inside `.table-wrap` without page-level horizontal overflow, and focus rings remain visible when tabbing.

## Batch PM.1 Super Admin organization registration: the tests that check it

Status: written, not run: owner check pending (no PHP, PHPUnit, or PostgreSQL available in the builder environment). No migration. Updated core grants in `database/roles/03_grant_core.sql` (`GRANT INSERT ON organizations, organization_features` and column-level `GRANT UPDATE (status, reader_connection_encrypted) ON organizations` to `gfh_core_app`): the owner must run `03_grant_core.sql` on `gfh_core_test`, local `gfh_core`, and later on the production core database. Owner must also run `php bin/publish-assets.php` to publish `templates/superadmin/assets/css/app.css`.

- `tests/Unit/SuperAdminBatchPm1UnitTest.php` (not run — no PHP available):
  - Audit value masking in `SuperAdminAuditQueryService`: hides `postgres://`, `postgresql://`, `password=`, `token=`, and 32+ character token-like runs as `[hidden]` at top level, nested maps, lists, and objects-in-lists before truncation; leaves ordinary values (and long ordinary sentences with spaces) untouched.
  - `ConnectionTargetGuard`: refuses non-5432 ports in all environments; outside production allows loopback/private hosts on port 5432; in production refuses unresolvable hosts and every non-public IP range (`127.0.0.1`, `10.0.0.1`, `172.16.0.1`, `192.168.1.1`, `169.254.169.254`, `0.0.0.0`, `::1`, `::`, `fc00::1`, `fd12:3456::1`, `fe80::1`, `::ffff:127.0.0.1`, mixed public+private DNS answers) and allows public IPv4/IPv6 addresses on port 5432.
  - `Modules` permission matrix: `super_admin` has `organizations:view` and `organizations:edit` (no `delete`); `group_viewer` remains view-only.
  - `SuperAdminProvisioningService`: service-level 403 refusal for `group_viewer`, org staff, inactive, and pending actors; validation of name, short name, slug shape, reserved slugs including `new`, unknown feature keys, branding invalid formats and WCAG contrast pair-drop notices, `gfh_app` / `gfh_reader` username rules, and `ConnectionTargetGuard`; stubbed reader connection checks (`migrations_pending` when `to_regclass` returns null, `ready` when `contract_version = 1`, `failed` on connect error or unsupported version) asserting only `SELECT current_user`, `to_regclass`, and `SELECT` on `org_contract.contract_info` are ever prepared/executed.
  - `database/roles/03_grant_core.sql` static checks: verifies `GRANT INSERT ON organizations, organization_features` and column-level `GRANT UPDATE (status, reader_connection_encrypted) ON organizations` to `gfh_core_app` with no table-level `UPDATE` or `DELETE` on `organizations`.
- `tests/Database/SuperAdminBatchPm1Test.php` (not run — no PHP available):
  - Role matrix & CSRF across `GET /superadmin/organizations`, `GET /superadmin/organizations/new`, `POST /superadmin/organizations`, and `GET /superadmin/organizations/{slug}/setup` (Super Admin allowed and sees `New organization` button; Group Viewer sees no button and receives 403 on all three new routes; org `admin`/`manager`/`staff`/`cashier` receive 403; guest and customer redirect to sign-in; missing/wrong `_csrf` on POST returns 403 and saves nothing).
  - Full validation errors through the HTTP form (including duplicate slug, reserved slug `new`, unknown feature, bad branding with contrast pair-drop notice, non-`gfh_app` / non-`gfh_reader` usernames, non-5432 port) and secret safety (both URL inputs are `type="password"` with `autocomplete="off"`, failed forms never repeat submitted URLs/hosts/passwords, and no response, audit row, or `app.log` line ever leaks a URL, host, password, or ciphertext).
  - Registration transaction & atomicity: creates exactly one `organizations` row with `status = 'suspended'`, enabled `organization_features`, validated branding, `connection_encrypted` decrypting back to the app URL, `reader_connection_encrypted` decrypting back to the reader URL, and one `organization.registered` core audit event with `app_label` and `reader_label` and zero secrets; failing connection checks, duplicate slugs, and a forced failure after the organization insert all leave zero rows behind.
  - Setup page (`GET /superadmin/organizations/{slug}/setup`): renders `migrations_pending` with exact `MIGRATOR_URL_<SLUG>`, `php bin/migrate.php --org=<slug>`, `04_grant_org.sql`, and `Check again`, then renders `ready` once the stubbed reader answers `contract_version = 1`, while stating the organization remains suspended until activated (PM.2) and sending `Cache-Control: no-store`.
  - PostgreSQL grants check against `gfh_core_test`: confirms `gfh_core_app` holds `INSERT` on `organizations` and `organization_features`, `UPDATE` on `organizations (status, reader_connection_encrypted)` only, and does NOT hold `UPDATE` on `connection_encrypted`, `name`, `slug`, or `DELETE` on `organizations`.
- Updated existing tests for PM.1 behavior: `SuperAdminFoundationTest` (new routes), `SuperAdminBatch1aTest` and `SuperAdminBatch1bTest` (`New organization` button shown for `super_admin` and hidden for `group_viewer`), `SuperAdminBatch1bUnitTest` (`testAuditDetailTruncatesLongValues` uses ordinary spaced text so it is not masked as a 32-char token), `SuperAdminBatch3a1Test` (checks `connection_encrypted` cannot be updated by `gfh_core_app`), `PermissionTest` (`organizations:edit`), and `OrganizationRegistryTest` (reserved slug `new` and optional `status`).

## Browser hand-check, Batch PM.1 Super Admin organization registration

First apply `database/roles/03_grant_core.sql` on `gfh_core` and `gfh_core_test`, run `php bin/publish-assets.php`, start the server (`php -S localhost:8000 -t public`), and sign in at `/superadmin/sign-in` as a `super_admin` (then repeat steps 1 and 6 as `group_viewer`).

1. **Header button & access (`/superadmin/organizations`):** Confirm the `New organization` button appears in the page header for `super_admin`. Sign in as `group_viewer`, confirm the button is absent, and confirm navigating directly to `/superadmin/organizations/new` or `/superadmin/organizations/demo/setup` answers 403.
2. **Validation & secret handling (`/superadmin/organizations/new`):** Submit invalid values (reserved slug `new`, low-contrast `ink`/`background` pair like `#eeeeee` and `#ffffff`, and a non-`gfh_app` URL with a distinctive dummy password). Confirm the top error summary and inline field errors appear, non-secret fields keep their values, both URL inputs are `type="password"` (`autocomplete="off"`), and inspecting the page source confirms the submitted URL and password are never echoed back.
3. **Register a prepared empty org database:** With a prepared empty PostgreSQL database (after `01_create_roles.sql` and `02_prepare_database.sql`), submit valid Identity, optional Features, optional Branding, and the `gfh_app` and `gfh_reader` URLs on port `5432`. Confirm you land on `/superadmin/organizations/<slug>/setup` with status `Suspended`, `Application login` = `Connected`, `Reader login` = `Migrations pending`, and exact Local (PowerShell) and Server (shell) commands showing `MIGRATOR_URL_<SLUG>`, `php bin/migrate.php --org=<slug>`, and `database/roles/04_grant_org.sql`.
4. **Migrate, grant, and Check again:** Run the displayed migration and `04_grant_org.sql` commands on that new database, then click **Check again**. Confirm `Reader login` updates to `Ready` while the organization remains `Suspended` (awaiting PM.2 activation).
5. **Audit log check (`/superadmin/audit`):** Open `/superadmin/audit` and inspect the `organization.registered` event. Confirm it shows your actor name, slug, name, short name, `suspended`, feature keys, branding keys, `app_label`, and `reader_label` with zero passwords, URLs, or ciphertexts.
6. **Phone width (`320 px`) & keyboard:** In DevTools responsive mode at `320 px` wide, check `/superadmin/organizations/new` and `/superadmin/organizations/<slug>/setup`. Confirm sections stack cleanly, code blocks scroll inside `.sa-code-block` without page-level overflow, and focus rings stay visible.

## Batch PM.2 Super Admin organization activation: the tests that check it

Status: written, not run: owner check pending (no PHP, PHPUnit, or PostgreSQL available in the builder environment). No migration and no grant edit (uses the column-level `UPDATE (status, reader_connection_encrypted)` grant on `organizations` from PM.1). Owner must run `php bin/publish-assets.php` to publish `templates/superadmin/assets/css/app.css`.

- `tests/Unit/SuperAdminBatchPm2UnitTest.php` (not run — no PHP available):
  - `SuperAdminOrganizationQueryService::presentSetupBadge()` across `active`, `archived`, and `suspended` with every reader state (`ok` v1, `ok` v2, `not_connected`, `unreachable`, `contract_mismatch`, `null`): `Setup pending` and `Ready to activate` appear only for `suspended` and never for `active` or `archived`.
  - `SuperAdminProvisioningService::activate()` service-level authorization: refuses `group_viewer`, org staff, inactive, and pending actors with 403 before touching PDO.
  - `SuperAdminProvisioningService::activate()` eligibility refusals (`already active`, `archived`, `not_connected`, `unreachable`, `contract_mismatch`, `migrations_pending`, malformed/unknown slug) with exact clear 422/404 messages and zero write SQL sent.
  - `OrganizationRepository::activateIfSuspended()` SQL allow-list: asserts the prepared statement updates only `organizations.status` (`UPDATE organizations SET status = 'active' WHERE id = :id AND status = 'suspended'`) and returns `false` when `rowCount() === 0` (stale/concurrent activation).
  - Token-only CSS check on `templates/superadmin/assets/css/app.css`.
- `tests/Database/SuperAdminBatchPm2Test.php` (not run — no PHP available):
  - Role matrix & CSRF on `POST /superadmin/organizations/{slug}/activate` and Activate button visibility on `/superadmin/organizations/{slug}/setup` and `/superadmin/organizations/{slug}` (Super Admin allowed and sees button only when suspended + contract v1 ready; Group Viewer sees zero Activate button and receives 403 on POST; org `admin`/`manager`/`staff`/`cashier` receive 403; guest and customer redirected/refused; missing/empty/wrong `_csrf` returns 403 and leaves status unchanged).
  - Activation happy path: suspended org with reader reporting contract v1 transitions to `active`, writes exactly one `organization.activated` core audit event with actor, slug, `previous_status = 'suspended'`, `status = 'active'`, and zero secrets; post-activation setup page says what happened, links to `/superadmin/organizations/{slug}`, and hides the Activate button.
  - Every ineligible state (`already active`, `archived`, `not_connected`, `unreachable`, `contract_mismatch`, `migrations_pending`) is refused with HTTP 422 and its clear message, and the `organizations` row plus `audit_log` remain completely unchanged.
  - Stale / repeated activation: submitting a second POST to `/superadmin/organizations/{slug}/activate` after activation is refused cleanly with HTTP 422 (`"This organization is already active."`), never HTTP 500, and writes no second audit event.
  - Labels & escaping: `Setup pending` and `Ready to activate` render on `/superadmin/organizations` and `/superadmin/organizations/{slug}` only for `suspended` organizations (never `active` or `archived`), with the suspended hint shown and HTML/script payloads in organization names escaped; zero extra organization queries beyond what the pages already run.
  - Narrow update check: verifies that activation statements sent to core PostgreSQL touch only `organizations.status` (never `name`, `slug`, `connection_encrypted`, `reader_connection_encrypted`, `branding`, `settings`, or `db_schema`) and verifies live `gfh_core_app` column-level grants suffice without widening.
- Updated `tests/Unit/SuperAdminFoundationTest.php` for `POST /superadmin/organizations/{slug}/activate` (registered with `SessionMiddleware('staff')`, `CsrfMiddleware`, and `RequireGroupMiddleware`).

## Browser hand-check, Batch PM.2 Super Admin organization activation (local demo setup)

First run `php bin/publish-assets.php`, start the server (`php -S localhost:8000 -t public`), and sign in at `/superadmin/sign-in` as a `super_admin` (then repeat the Group Viewer check in step 6).

1. **Register a prepared empty org database:** Create and prepare a fresh local PostgreSQL database (`createdb`, `01_create_roles.sql`, `02_prepare_database.sql`), then register it at `/superadmin/organizations/new` (e.g. slug `demo-pm2`). Confirm you land on `/superadmin/organizations/demo-pm2/setup` with status `Suspended`, `Reader login` = `Migrations pending`, and no **Activate organization** button.
2. **Verify `Setup pending` label:** Open `/superadmin/organizations` and `/superadmin/organizations/demo-pm2`. Confirm `demo-pm2` shows both `Suspended` and `Setup pending`, the one-line hint (`A suspended organization may still be awaiting setup or may have been suspended on purpose.`) is visible, active organizations (such as `demo`) show neither setup badge, and no **Activate organization** button is shown yet.
3. **Migrate, grant, and Check again:** Run the displayed `MIGRATOR_URL_DEMO_PM2`, `php bin/migrate.php --org=demo-pm2`, and `database/roles/04_grant_org.sql` commands, then click **Check again** on `/superadmin/organizations/demo-pm2/setup`. Confirm `Reader login` changes to `Ready`, the badge reads `Ready to activate`, and the **Activate organization** button appears on both `/superadmin/organizations/demo-pm2/setup` and `/superadmin/organizations/demo-pm2` (and `/superadmin/organizations` now shows `Ready to activate` next to `Suspended`).
4. **Activate and verify stale-form refusal:** Open `/superadmin/organizations/demo-pm2/setup` in two tabs. Click **Activate organization** in tab 1: confirm you land back on `/superadmin/organizations/demo-pm2/setup` with the green `Organization activated.` banner, `Active` status badge, the **Organization activated** card with **Open organization detail** linking to `/superadmin/organizations/demo-pm2`, and no Activate button. Switch to tab 2 and click the stale **Activate organization** button: confirm a clean error banner (`This organization is already active.`) renders with no 500 error.
5. **Detail page & audit log check:** Follow **Open organization detail** to `/superadmin/organizations/demo-pm2` and confirm status is `Active`, neither `Setup pending` nor `Ready to activate` appears, and health panels load normally. Open `/superadmin/audit` and inspect `organization.activated`: confirm actor, `slug`, `previous_status` = `suspended`, `status` = `active`, and zero secrets.
6. **Group Viewer & phone width (`320 px`):** Sign in as `group_viewer` while another suspended organization is `Ready to activate`; confirm the badge and hint show on `/superadmin/organizations` and `/superadmin/organizations/{slug}`, no **Activate organization** button appears, and a crafted POST to `/superadmin/organizations/{slug}/activate` returns 403. Check `/superadmin/organizations`, `/superadmin/organizations/{slug}`, and `/superadmin/organizations/{slug}/setup` at `320 px` wide for clean badge wrapping and zero horizontal page overflow.

## Batch FONT-1 Font preload across all four layouts: the tests that check it

Status: written, not run: owner check pending (no PHP or PHPUnit available in the builder environment). No migration, no grant edit, no route change, no change to `public/assets/css/fonts.css` or `public/assets/`, and no change to the POS service worker.

- `tests/Unit/FontPreloadTest.php` (not run — no PHP available):
  - Renders all four layouts (`templates/admin/layout.php`, `templates/shop/layout.php`, `templates/pos/layout.php`, and `templates/superadmin/layout.php` in both full and bare sign-in modes) at root (`""`) and under a base path (`"/gfh"`) through `AppView` and `SuperAdminView`.
  - Verifies each layout contains exactly the four chosen latin WOFF2 preload links (`inter-regular.woff2`, `inter-semibold.woff2`, `source-serif-4-semibold.woff2`, `source-serif-4-bold.woff2`), never more than four, each with `as="font"`, `type="font/woff2"`, and `crossorigin`, placed strictly before the first `<link rel="stylesheet">`.
  - Verifies every preload `href` is root-relative with no external host, resolves to an existing valid WOFF2 binary under `public/assets/fonts/` (including under a base path), is not a `-ext-` subset, and is declared in `public/assets/css/fonts.css`.
  - Verifies `PosServiceWorker::precacheUrls()` includes every preloaded POS font URL at both root and base-path installs so offline shell caching stays aligned.

## Browser hand-check, Batch FONT-1 Font preload

Start the local server (`php -S localhost:8000 -t public`) and open any page in Admin, Shop, POS, or Super Admin (for example `/superadmin`, `/demo/admin`, `/demo/shop`, or `/demo/pos`):

1. Open the browser DevTools **Network** tab with **Disable cache** unticked and reload the page.
2. Confirm the four preloaded WOFF2 files (`inter-regular.woff2`, `inter-semibold.woff2`, `source-serif-4-semibold.woff2`, `source-serif-4-bold.woff2`) show **Initiator: preload** (or equivalent preload initiator) and start downloading at the same time as the stylesheets.
3. Watch the page title and headings during first paint and reload: confirm the title no longer changes size or shifts sideways after the first paint.


## Batch SA.3b-1 Super Admin sales consolidation logic: the tests that check it

Status: written, not run: owner check pending (no PHP, PHPUnit, or PostgreSQL available in the builder environment). No migration, no grant edit, no route change, no page/view change, and no asset change.

- `tests/Unit/SuperAdminBatch3b1UnitTest.php` (not run — no PHP available):
  - `SuperAdminPeriod`: Asia/Manila boundaries (16:30 UTC -> next Manila day), `today` / `month_to_date` / `last_30_days` presets, `day` / `month` / `year` / `range` edges (including leap-year Feb 2024 vs 2026), equal-length prior periods, and field errors (without throwing) for invalid inputs (`2026-02-30`, `2026-13`, `from > to`, etc.).
  - `SuperAdminConsolidationService`: fixed-fixture aggregation across three organizations (full completeness, partial completeness, and no sales), exact decimal string totals with zero PHP floats, net-sales-weighted group `cost_complete_pct` (`"weighted by net sales"`), `"No sales in period"` (never `0%` or `0.00` profit), prior-period comparison and variance, and per-day series.
  - Failure handling & permissions: `unreachable`, `not_connected`, and `contract_mismatch` organizations are excluded with their state; all-down returns a clean empty result; unauthorized actors receive 403 and invalid periods return field errors before contacting any organization; each organization is contacted at most once per request with read-only SQL only.
- `tests/Database/SuperAdminBatch3b1Test.php` (not run — no PHP available):
  - `Services::superAdminConsolidation()` registration against real PostgreSQL core DB (never calling the app connection factory).
  - Multi-organization consolidation across connected and failed (`unreachable`, `not_connected`, `contract_mismatch`) organizations with single-contact memoization, read-only `org_contract.*` SQL only, and zero floats.
  - Role matrix (`super_admin` and `group_viewer` allowed; org roles refused 403 without contacting any organization) and live `gfh_reader` `dailySales()` check against `gfh_org_test` (when `GFH_TEST_READER_URL` is set).

## Browser hand-check, Batch SA.3b-1 Super Admin sales consolidation logic

No Super Admin pages or templates change in SA.3b-1 (pure consolidation logic only). After running the PHPUnit suites, confirm `/superadmin` and `/superadmin/reports` still load normally with no PHP warnings or errors.
## Batch SA.3b-2 Super Admin Overview financials and Consolidated Reports: the tests that check it

Status: written, not run: owner check pending (no PHP, PHPUnit, Node, or PostgreSQL available in the builder environment). No migration, no grant edit, no route change, and no change to `OrganizationContractReader` or `SuperAdminConsolidationService`. Owner must run `php bin/publish-assets.php` to publish `templates/superadmin/assets/css/app.css` and `templates/superadmin/assets/js/charts.js`.

- `tests/Unit/SuperAdminBatch3b2UnitTest.php` (not run — no PHP available):
  - Service-level authorization on `SuperAdminOverviewService::overview()` and `SuperAdminReportsService::report()`: refuses org staff, inactive, and pending actors with HTTP 403 before contacting any organization.
  - `SuperAdminOverviewService` in `Today` mode: headline KPIs stay on today while `sparkline_series` uses trailing 7 days, operational indicators aggregate across connected organizations, alerts group by organization, and broken organizations are excluded cleanly with single-contact memoization.
  - `SuperAdminReportsService`: invalid dates (`2026-02-30`) and reversed ranges (`from > to`) return field errors before contacting any organization; `Year` mode groups daily series into 12 calendar months with exact `Decimal` math and net-sales-weighted `cost_complete_pct`.
  - Static template and CSS checks: zero `Gross Margin` column, zero external `http://`/`https://` hosts, and token-only `templates/superadmin/assets/css/app.css`.
- `tests/Database/SuperAdminBatch3b2Test.php` (not run — no PHP available):
  - Role matrix on `/superadmin` and `/superadmin/reports` through real `App`/`Router`/`core/routes.php` (`super_admin` and `group_viewer` 200 with `no-store`; org `admin`/`manager`/`staff`/`cashier` 403; guest and customer redirected to sign-in).
  - End-to-end rendering of Overview (`?period=today`) and all 4 Reports tabs (`breakdown`, `comparison` with `compare=1`, `stages`, `measures`), HTML escaping of organization names, alert messages, stage labels, and measure labels, inclusion/exclusion notice, single-contact-per-org-per-request, zero write SQL, zero app-connection calls, zero secrets, and zero `Gross Margin` column.
  - Empty states and all-organizations-down graceful 200 notices, plus HTTP 422 inline field errors on invalid periods (`?period=bogus`, `2026-02-30`, `2026-13`, `from > to`).
- `tests/js/superadmin-charts.test.js` (not run — no Node available):
  - Verifies `readChartTheme`, `buildChartConfig` (line, bar, and sparkline without axes/legend/tooltips/points), `mountSuperAdminCharts`, and absence of `innerHTML` sinks or external hosts in `templates/superadmin/assets/js/charts.js`.
- Updated `tests/Database/SuperAdminBatch1aTest.php` (`'reports'` placeholder flag `true` -> `false` and updated subtitle).

## Browser hand-check, Batch SA.3b-2 Super Admin Overview financials and Consolidated Reports

First run `php bin/publish-assets.php`, start the server (`php -S localhost:8000 -t public`), and sign in at `/superadmin/sign-in` as a `super_admin` (then repeat read-only checks as `group_viewer`):

1. **Overview period presets (`/superadmin`):** Switch between `Today`, `Month to date`, and `Last 30 days`. Confirm the 5 KPI cards update, `Today` keeps headline figures on today while showing trailing 7-day sparklines, and no `Gross Margin` column appears anywhere.
2. **Overview charts, indicators & alerts (`/superadmin`):** Confirm **Gross Profit and Net Sales Trend** and **Organization Performance** render via the local `chart.js` with expandable data tables, **Current cross-organization indicators** displays the snapshot note (`Current snapshot, not filtered by the period.`), and **Important organization alerts** groups active alerts by organization with links to `/superadmin/organizations/{slug}`.
3. **Consolidated Reports filters & tabs (`/superadmin/reports`):** Test `Day`, `Month`, `Year` (12 monthly rows), and `Date range`, select organization chips, toggle `Compare to prior period`, and switch across all 4 tabs (`Period breakdown`, `Organization comparison`, `Order stages`, `Extension measures`). Confirm URL query parameters stay shareable, totals match, and no CSV export or `Gross Margin` column exists.
4. **Invalid period & broken org handling:** Visit `/superadmin?period=bogus` and `/superadmin/reports?type=day&date=2026-02-30` and confirm clean inline errors with HTTP 422 (no 500). With one organization disconnected or unreachable, confirm the inclusion count (`X of Y active organizations`) and exclusion notice appear without breaking the page.
5. **Responsive & zero-JS check:** In DevTools at `320 px` width and with JavaScript disabled, confirm Overview and Reports remain legible with zero horizontal page overflow and accessible data tables.

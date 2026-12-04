# Project Map — Fajnesklady.cz

Reference for spec writing & implementation. Regenerate if structure drifts significantly. Generated 2026-07-03.

Stack: PHP 8.5 (Docker image `ghcr.io/thedevs-cz/php:8.5-fajnesklady`) · Symfony · Postgres 17 · FrankenPHP · Tailwind · Stimulus.

## Routes

### Public (unauthenticated)
- `/` → `HomeController` — landing (places overview via `GetHomepagePlaces`)
- `/register` → `RegisterController` — customer signup
- `/login` → `LoginController`
- `/logout` → `LogoutController`
- `/reset-password/request` → `RequestPasswordResetController`
- `/reset-password/reset/{token}` → `ResetPasswordController`
- `/verify-email` → `VerifyEmailController`
- `/verify-email/confirmation` → `VerifyEmailConfirmationController`
- `/resend-verification-email` → `ResendVerificationEmailController`
- `/registrace-pronajimatele` → `LandlordRegisterController` — landlord signup
- `/pronajimatel/cekani-na-overeni` → `LandlordAwaitingVerificationController`

### Public — Place browsing & ordering (Public\*)
- `/pobocka/{id}` → `PlaceDetailController`
- `/pobocka/{id}/cenik` → `PlacePricelistController` — placeholder rendered by the `${PRICELIST_URL}` token in VOP
- `/objednavka/{placeId}/{storageTypeId}/{storageId?}` → `OrderCreateController`
- `/objednavka/{placeId}/{storageTypeId}/{storageId}/prijmout` → `OrderAcceptController`
- `/objednavka/prodlouzit/{previousOrderId}` → `OrderRenewController` (UriSigner-protected) — one-click renew from finished/expiring order
- `/objednavka/{id}/platba` → `OrderPaymentController`
- `/objednavka/{id}/platba/iniciovat` → `PaymentInitiateController`
- `/objednavka/{id}/platba/navrat` → `PaymentReturnController`
- `/objednavka/{id}/platba/dluh` → `OrderDebtPaymentController` — onboarding debt payment page
- `/objednavka/{id}/platba/dluh/iniciovat` → `DebtPaymentInitiateController`
- `/objednavka/{id}/platba/dluh/navrat` → `DebtPaymentReturnController`
- `/objednavka/{id}/stav` → `OrderStatusController` (UriSigner-protected lifecycle-aware permalink)
- `/objednavka/{id}/dokumenty/smlouva.pdf` → `OrderContractDownloadController` (UriSigner-protected)
- `/objednavka/{id}/dokumenty/faktura/{invoiceId}.pdf` → `OrderInvoiceDownloadController` (UriSigner-protected)
- `/objednavka/{id}/dokumenty/mapa.png` → `OrderMapDownloadController` (UriSigner-protected)
- `/objednavka/{id}/dokumenty/vop.pdf` → `OrderVopDownloadController` (UriSigner-protected)
- `/smlouva/{contractId}/prodlouzit` → `ContractProlongController` (UriSigner-protected) — prolongation page, spec 077
- `/smlouva/{contractId}/prodlouzit/karta` → `ContractCardSetupController` (UriSigner-protected) — bank→card switch during prolongation
- `/smlouva/{contractId}/prodlouzit/karta/iniciovat` → `ContractCardSetupInitiateController` (UriSigner-protected, POST)
- `/smlouva/{contractId}/prodlouzit/karta/navrat` → `ContractCardSetupReturnController` — GoPay return from card setup
- `/pokuta/{id}/platba` → `FinePaymentController` — fine payment page (GoPay / bank transfer QR)
- `/pokuta/{id}/platba/iniciovat` → `FinePaymentInitiateController`
- `/pokuta/{id}/platba/navrat` → `FinePaymentReturnController`
- `/predavaci-protokol/{id}` → `Public\HandoverViewController` (UriSigner-protected — signed link mailed to tenant; lets them upload signature/photos without logging in)
- `/podpis/{token}` → `CustomerSigningController` — onboarding signing page; situation-aware parity with the order flow (scenario B renders the shared `templates/public/_contract_terms.html.twig`; scenario A previews the uploaded contract; contextual logos + recurring consent; spec 072)
- `/podpis/{token}/smlouva` → `Public\CustomerSigningContractController` — serves the admin-uploaded contract inline for the scenario-A signing preview (signing-token-gated, path-confined to `var/contracts`; spec 072)
- `/podpis/{token}/zpusob-platby` → `Public\CustomerPaymentChoiceController` — dedicated payment-choice step for a **deferred** admin onboarding (`Order.customerChoosesPayment`): the customer picks method + frequency (via `OnboardingPaymentChoiceForm` Live Component) before signing; `ChooseOnboardingPaymentCommand` locks price + billing mode + VS. Signing-token-gated; `/podpis/{token}` 302-redirects here while `Order.isAwaitingPaymentChoice()` (spec 088)
- `/podpis/dokonceno/{id}` → `CustomerSigningCompleteController`
- `/opakovana-platba/{contractId}/zrusit` → `CancelRecurringPaymentController` (UriSigner-protected)
- `/vzor-smlouvy` → `ContractSampleController` — sample contract PDF
- `/qr-platba/{variableSymbol}/{amountInHaler}` → `QrPaymentImageController` (UriSigner-protected) — SPD bank-transfer QR PNG (VS + amount in haléře)
- `/pouceni-spotrebitele` → `ConsumerNoticeController`
- `/ochrana-osobnich-udaju` → `PrivacyPolicyController`
- `/obchodni-podminky` → `TermsAndConditionsController`
- `/podminky-opakovanych-plateb` → `RecurringPaymentsTermsController`
- `/webhook/gopay` → `PaymentNotificationController`

### Portal (shared, authenticated)
- `/portal/profile` → `ProfileController`
- `/portal/profile/edit` → `ProfileEditController`
- `/portal/profile/billing` → `BillingInfoController`
- `/portal/profile/change-password` → `ChangePasswordController`

### Portal — User/Tenant (Portal\User\*)
- `/portal/objednavky` → `OrderListController`
- `/portal/objednavky/{id}` → `OrderDetailController`
- `/portal/objednavky/{id}/zrusit` → `OrderCancelController`
- `/portal/objednavky/{id}/vop.pdf` → `VopPdfController` — per-order VOP snapshot with placeholders resolved
- `/portal/smlouvy/{id}/stahnout` → `ContractDownloadController`
- `/portal/smlouvy/{id}/pdf` → `ContractPdfController`
- `/portal/smlouvy/{id}/ukoncit` → `ContractTerminateController`
- `/portal/faktury/{id}/pdf` → `InvoicePdfController`
- `/portal/pobocky` → `PlaceBrowseListController`
- `/portal/pobocka/{id}` → `PlaceBrowseDetailController`
- `/portal/predavaci-protokol/{id}` → `HandoverViewController`

### Portal — Landlord (ROLE_LANDLORD)
- `/portal/dashboard` → `DashboardController`
- `/portal/hledat` → `GlobalSearchController` — JSON backend of the ⌘K search palette (sidebar top / mobile header). Admin unscoped; landlord scoped to `storage.owner_id` (orders, customers, units) + owned/PlaceAccess places. SQL in `GlobalSearchRepository`, diacritics folded via `App\Value\SearchTerm` (no `unaccent`). UI: `templates/portal/_global_search.html.twig` + `global_search_controller.js`; recents in localStorage per user id
- `/portal/calendar` → `CalendarController`
- `/portal/places` → `PlaceListController`
- `/portal/places/create` → `PlaceCreateController`
- `/portal/places/{id}` → `PlaceDetailController`
- `/portal/places/{id}/edit` → `PlaceEditController`
- `/portal/places/{id}/delete` → `PlaceDeleteController`
- `/portal/places/propose` → `PlaceProposeController`
- `/portal/places/{placeId}/request-access` → `PlaceAccessRequestController`
- `/portal/places/{placeId}/obsazenost` → `PlaceOccupancyController` — occupancy map with date-shifting Live Component
- `/portal/places/{placeId}/finance` → `PlaceFinanceController` — chart + KPI tiles + monthly revenue table
- `/portal/places/{placeId}/smlouvy` → `PlaceContractsController` — chip-filtered contracts list (active/expiring/upcoming/recent)
- `/portal/places/{placeId}/canvas` → `StorageCanvasController`
- `/portal/places/{placeId}/access-codes` → `PlaceAccessCodesController`
- `/portal/places/{placeId}/access-codes/bulk-generate` → `PlaceAccessCodesBulkGenerateController` (POST)
- `/portal/places/{placeId}/access-codes/reset` → `PlaceAccessCodesResetController` (POST)
- `/portal/places/{placeId}/access-codes/exclude` → `PlaceAccessCodesExcludeController` (POST) — manual lock-code exclusion, spec 082
- `/portal/places/{placeId}/access-codes/exclusions/{usageId}/remove` → `PlaceAccessCodesUnexcludeController` (POST)
- `/portal/places/{placeId}/storages` → `StorageListController`
- `/portal/places/{placeId}/storages/export` → `StorageExportController`
- `/portal/places/{placeId}/storage-types` → `StorageTypeListController`
- `/portal/places/{placeId}/storage-types/create` → `StorageTypeCreateController`
- `/portal/places/{placeId}/storage-types/reorder` → `StorageTypeReorderController` (POST) — drag-and-drop ordering
- `/portal/places/{placeId}/storage-types/{id}/edit` → `StorageTypeEditController`
- `/portal/places/{placeId}/storage-types/{id}/delete` → `StorageTypeDeleteController`
- `/portal/places/{placeId}/storage-types/{id}/obsazenost` → `StorageTypeOccupancyController`
- `/portal/places/{placeId}/storage-types/{storageTypeId}/photos/{photoId}/delete` → `StorageTypePhotoDeleteController`
- `/portal/storages/{id}/edit` → `StorageEditController`
- `/portal/storages/{id}/delete` → `StorageDeleteController`
- `/portal/storages/{storageId}/photos/{photoId}/delete` → `StoragePhotoDeleteController`
- `/portal/unavailabilities` → `StorageUnavailabilityListController`
- `/portal/unavailabilities/create` → `StorageUnavailabilityCreateController`
- `/portal/unavailabilities/{id}/delete` → `StorageUnavailabilityDeleteController`
- `/portal/landlord/orders` → `LandlordOrderListController`
- `/portal/landlord/orders/{id}` → `LandlordOrderDetailController`
- `/portal/landlord/orders/{id}/cancel` → `LandlordOrderCancelController`
- `/portal/landlord/orders/export` → `LandlordOrderExportController`
- `/portal/landlord/self-billing` → `SelfBillingInvoiceListController`
- `/portal/landlord/self-billing/{id}` → `SelfBillingInvoiceDetailController`
- `/portal/landlord/self-billing/{id}/pdf` → `SelfBillingInvoicePdfController`
- `/portal/landlord/self-billing/export` → `LandlordSelfBillingExportController`
- `/portal/pronajimatel/predavaci-protokol/{id}` → `LandlordHandoverViewController`
- `/portal/pronajimatel/predavaci-protokol/{id}/generate-code` → `LandlordHandoverGenerateCodeController` (POST)
- `/portal/users` → `UserListController`
- `/portal/users/export` → `UserExportController`
- `/portal/users/{id}` → `UserViewController`
- `/portal/users/{id}/edit` → `UserEditController`
- `/portal/users/{id}/activate` → `UserActivateController`
- `/portal/users/{id}/deactivate` → `UserDeactivateController`
- `/portal/users/{id}/verify` → `UserVerifyController`
- `/portal/users/{id}/change-password` → `UserChangePasswordController` — admin sets another user's password (≠ self-service)

### Portal — Admin (ROLE_ADMIN, Admin\* and Portal\Admin\*)
- `/portal/admin/orders` → `AdminOrderListController`
- `/portal/admin/orders/{id}` → `AdminOrderDetailController`
- `/portal/admin/orders/{id}/cancel` → `AdminOrderCancelController`
- `/portal/admin/orders/{id}/resend-signing-link` → `AdminOrderResendSigningLinkController` (POST; re-dispatches `AdminOnboardingInitiated`)
- `/portal/admin/orders/{id}/send-billing-reminder` → `AdminOrderSendBillingReminderController` (POST; re-dispatches `ManualBillingPaymentRequested`)
- `/portal/admin/orders/{id}/send-fine-reminder/{fineId}` → `AdminOrderSendFineReminderController` (POST; re-dispatches `FinePaymentReminderRequested`)
- `/portal/admin/orders/{id}/send-onboarding-reminder` → `AdminOrderSendOnboardingReminderController` (POST; re-dispatches `OnboardingPaymentReminderRequested`)
- `/portal/admin/orders/export` → `AdminOrderExportController`
- `/portal/admin/places` → `AdminPlaceListController`
- `/portal/admin/places/export` → `AdminPlaceExportController`
- `/portal/admin/contracts/{id}/advance-notice` → `AdminContractAdvanceNoticeController`
- `/portal/admin/contracts/{id}/terminate` → `AdminContractTerminateController` — immediate or with-notice termination
- `/portal/admin/pokuty` → `AdminFineListController` — fine management list
- `/portal/admin/pokuty/vytvorit/{contractId}` → `AdminFineCreateController` — issue a fine against a contract
- `/portal/admin/pokuty/{id}/zrusit` → `AdminFineCancelController`
- `/portal/admin/pokuty/export` → `AdminFineExportController`
- `/portal/admin/po-splatnosti` → `AdminOverdueController` — overdue contracts dashboard
- `/portal/admin/po-splatnosti/export` → `AdminOverdueExportController`
- `/portal/admin/bankovni-platby` → `AdminBankPaymentsController` — FIO bank transaction reconciliation
- `/portal/admin/bankovni-platby/{id}/ignorovat` → `AdminBankTransactionIgnoreController` (POST) — mark non-related transaction ignored
- `/portal/admin/bankovni-platby/{id}/obnovit` → `AdminBankTransactionUnignoreController` (POST)
- `/portal/admin/email-log` → `AdminEmailLogController`
- `/portal/admin/email-log/{id}` → `AdminEmailLogDetailController`
- `/portal/admin/email-log/export` → `AdminEmailLogExportController`
- `/portal/admin/audit-log` → `AdminAuditLogController`
- `/portal/admin/audit-log/export` → `AdminAuditLogExportController`
- `/portal/admin/operace` → `AdminOperationsController` — operations hub (handovers, expiring contracts, onboarding, prepayment)
- `/portal/admin/nastaveni` → `AdminSettingsController` — platform settings (bank transfer surcharge, overdue termination days)
- `/portal/admin/onboarding` → `AdminOnboardingController` — unified dynamic Live Component form (spec 050; replaces former separate digital/migrate controllers)
- `/portal/admin/predavaci-protokol/{id}` → `AdminHandoverViewController` — read-only handover protocol view + fill-as CTAs
- `/portal/admin/predavaci-protokol/{id}/preskocit-najemce` → `AdminHandoverSkipTenantController` (POST) — skip unreachable tenant, spec 083
- `/portal/admin/place-access-requests` → `PlaceAccessRequestListController`
- `/portal/admin/place-access-requests/{id}/approve` → `PlaceAccessRequestApproveController`
- `/portal/admin/place-access-requests/{id}/deny` → `PlaceAccessRequestDenyController`

### API
- `POST /api/places/{placeId}/storages` → `Api\StorageApiCreateController`
- `PUT /api/places/{placeId}/storages/{storageId}` → `Api\StorageApiUpdateController`
- `DELETE /api/places/{placeId}/storages/{storageId}` → `Api\StorageApiDeleteController`
- `POST /api/places/{placeId}/storages/generate-code` → `Api\StorageApiGenerateCodeController`
- `GET /api/ares/{companyId}` → `Api\AresLookupController`
- `GET /api/address/suggest` → `Api\AddressSuggestController` — rate-limited Photon (Komoot) autocomplete; backs the address field on the order/billing forms
- (Shared validation in `Api\StorageApiValidationTrait`)

### Ops
- `/-/health-check/liveness` → `HealthCheckController`

## Entities

| Entity | Purpose | Key relations / notes |
|---|---|---|
| `User` (records events) | Platform user (tenant/landlord/admin); records events via `HasEvents` | billing info; orders, places, contracts, audit logs |
| `Place` | Physical storage location | owner:User; storages, storage types; carries storage-code config; latitude/longitude used by `PlaceAddressFormatter` for navigation links |
| `Storage` | Unit inside a place | user, storageType, place; photos, unavailability; nullable `storageCode`; `status` column is display-only and reconciled by `StorageStatusReconciler` — never gate a booking on it |
| `StorageType` | Template/category for storage | place; storages, photos; `adminOnly` flag hides it from public ordering; `position` drives drag-and-drop ordering |
| `StoragePhoto` / `StorageTypePhoto` | Images | parent |
| `StorageUnavailability` | Blackout period | storage, user |
| `Order` (records events) | Rental request/booking; carries `individualMonthlyAmount`, `paidThroughDate`, `billingMode` from admin onboarding; open-ended rentals are legacy-only (`isUnlimited()` = `endDate === null`; every new order has a concrete endDate — spec 076) | user, storage; contract; invoices |
| `Contract` (records events) | Legal rental agreement; `individualMonthlyAmount` override survives storage-price changes; every change records a `ContractPriceChanged` event; `billingMode` (`BillingMode` enum) is locked at order completion and drives recurring vs manual billing; `prolong()` is the ONLY way a contract continues past its endDate (spec 077 — records `ContractProlonged`; blocks its storage open-endedly so the customer can always prolong); `pendingCardSetupPaymentId` tracks an in-flight bank→card switch; `daysUntilExternalPrepaymentEnds()` reports remaining external-prepayment days for customer banners; `paymentDemandSentAt` tracks VOP XI compliance demand timing | order(1:1), user, storage; tracks signing, termination, recurring/manual payment |
| `ContractPriceChange` | Append-only audit row per `applyIndividualMonthlyAmount` call (previous → new amount, actor, reason); persisted by `PersistContractPriceChangeHandler` on `ContractPriceChanged` | contract, changedBy:User? |
| `ContractProlongation` | Append-only audit row per `prolong()` call (previous → new end date, actor, billing snapshot after); persisted by `PersistContractProlongationHandler` on `ContractProlonged` (spec 077) | contract, prolongedBy:User? |
| `Fine` (records events) | Contractual penalty per VOP Section IV; `FineType` enum (DIRTY_STORAGE / NON_RETURN / LATE_PAYMENT / CUSTOM); unique `variableSymbol` for bank transfer matching; GoPay one-off or bank transfer payment; `isPayable()` guard; Fakturoid invoice issued on payment (spec 081, via `InvoicingService::issueInvoiceForFine` in `SendFinePaidEmailHandler`) | contract, user; `FineIssued`/`FinePaid` events |
| `ManualPaymentRequest` | One row per (Contract, billing cycle) for `MANUAL_RECURRING` contracts and upfront tranches. Tracks per-stage reminder dispatch (`initial`, `d_minus_2`, `d_zero`, `d_plus_3`, `d_plus_7`) and the GoPay/bank transfer payment for that cycle. Unique on `(contract_id, period_start)` | contract |
| `Invoice` (records events) | Customer bill; nullable `fine` relation for fine invoices (spec 081) | order, user, fine? |
| `SelfBillingInvoice` | Landlord revenue invoice | landlord; payments |
| `Payment` | Payment tx | selfBillingInvoice, order, contract, storage; GoPay status |
| `BankAccountMapping` | Maps sender bank account → order/user for FIO reconciliation; unique on `(accountNumber, order)` | user, order, createdBy:User |
| `BankTransaction` | FIO bank transaction record; auto/manual pairing to order/contract; unique on `fioTransactionId`; status: unmatched/matched/ignored (admin ignore/unignore actions) | pairedOrder, pairedContract, pairedBy:User |
| `PlatformSettings` | Singleton admin-configurable settings; `bankTransferSurchargeInHaler` (default 10 000 = 100 CZK), `overdueTerminationDays` (default 7, min 7 = VOP čl. XI floor — drives `app:terminate-overdue-contracts`) | — |
| `HandoverProtocol` (records events) | Check-in/out doc; `tenantSkippedAt`/`tenantSkippedBy` + `skipTenantSide()` let an admin waive an unreachable tenant (spec 083 — completes immediately when landlord side done) | contract(1:1); photos. Lives only inside the 7-day handover window (`Contract::isWithinHandoverWindow()`): reminders and lock-code changes ignore protocols outside it, and a prolongation discards an untouched premature protocol (`DiscardPrematureHandoverOnContractProlongedHandler`) |
| `HandoverPhoto` | Image in handover | handoverProtocol |
| `PlaceAccessRequest` (records events) | Request manager access | requester, place, approver |
| `PlaceAccess` | Granted access | place, user |
| `PlaceChangeRequest` | Update place request | user, place, processor |
| `CreatePlaceRequest` | Application to create place | requester, place |
| `PlaceStorageCodeUsage` | Tracks issued lock codes at a place; `type` (`StorageCodeUsageType` USED/EXCLUDED) supports manual exclusions + guaranteed retirement (spec 082) | place; supports bulk + on-demand allocation |
| `EmailLog` | Persistent record of every outbound email (status, recipient, template, payload) | user (nullable); written out-of-band so survives rollback |
| `OverdueDigestSent` | Audit row marking a daily overdue digest e-mail was sent to one admin (unique per admin per day) | admin:User |
| `OnboardingReminderSent` | Idempotency row for `app:send-onboarding-payment-reminders` (D+2 / D+5 stages). Unique on `(order_id, stage)` | order |
| `AuditLog` | Activity log | user |
| `ResetPasswordRequest` | Password reset token | user |
| `LandlordInvoiceSequence` | Invoice numbering | landlord |

`EntityWithEvents` interface + `HasEvents` trait power domain-event recording (`User`, `Order`, `Contract`, `Fine`, `Invoice`, `HandoverProtocol`, `PlaceAccessRequest`). `#[HasDeleteDomainEvent(...)]` on entity wires delete-time events. `DomainEventsSubscriber` + `DispatchDomainEventsMiddleware` flush recorded events through the event bus on transaction commit.

## Commands (write ops)

User / auth: RegisterUser, RegisterLandlord, VerifyEmail, ResendVerificationEmail, RequestPasswordReset, ResetPassword, ChangePassword, SetUserPassword, UpdateProfile, UpdateBillingInfo, ActivateUser, DeactivateUser, VerifyUserByAdmin, ChangeUserRole, AdminUpdateUser, GetOrCreateUserByEmail.

Place / storage: CreatePlace, UpdatePlace, DeletePlace, UpdatePlaceStorageCodeConfig, CreateStorage, UpdateStorage, DeleteStorage, AddStoragePhoto, DeleteStoragePhoto, CreateStorageType, UpdateStorageType, DeleteStorageType, ReorderStorageTypes, AddStorageTypePhoto, DeleteStorageTypePhoto, CreateStorageUnavailability, DeleteStorageUnavailability, BulkGenerateStorageCodes, ReleaseUnusedStorageCodes, ExcludeStorageCodes, RemoveStorageCodeExclusion.

Order / payment / contract: CreateOrder, CancelOrder, CompleteOrder, ExpireOrder, AcceptOrderTerms, SignOrder, SetOrderPaymentPreferences, ConfirmOrderPayment, InitiatePayment, InitiateDebtPayment, IssueInvoiceForOrder, ProcessPaymentNotification, ProcessBankTransferPayment, ProcessBankTransferDebtPayment, ProcessIncomingBankTransaction, IgnoreBankTransaction, UnignoreBankTransaction, ChargeRecurringPayment, CancelRecurringPayment, ProlongContract, InitiateCardSetup, RequestTerminationNotice, AdminTerminateContract, DispatchManualBillingNotification, DispatchOnboardingReminder.

Fines: IssueFine, CancelFine, InitiateFinePayment.

Onboarding (admin-driven): AdminOnboarding, CustomerSignOnboarding.

Place access / handover: RequestPlaceAccess, ApprovePlaceAccessRequest, DenyPlaceAccessRequest, CreateHandoverProtocol, CompleteLandlordHandover, CompleteTenantHandover, SkipTenantHandover, AddHandoverPhoto, RemoveHandoverPhoto.

Self-billing: GenerateSelfBillingInvoice.

Settings: UpdatePlatformSettings.

## Queries

`QueryBus` (typed via `QueryMessage<TResult>`) + `Get*Query` handlers. Each has matching `Get*Result` DTO.

GetDashboardStats, GetLandlordDashboardStats, GetPlaceDashboardStats, GetAdminRevenueChart, GetLandlordRevenueChart, GetPlaceRevenueChart, GetHomepagePlaces (rows: `GetHomepagePlaceRow` + `GetHomepagePlaceTypeRow` — public homepage overview, 30-day availability, lowest price), GetPlaceTypeOccupancyOverview (rows: `GetPlaceTypeOccupancyRow`), GetStorageTypeOccupancy.

## Domain Events

User / auth: UserRegistered, EmailVerified, PasswordResetRequested, PasswordChangedByAdmin, LandlordRegistered, AdminOnboardingInitiated.

Order: OrderCreated, OrderPlaced, OrderPaid, OrderCompleted, OrderCancelled, OrderExpired.

Place / handover: PlaceProposed, PlaceAccessRequested, PlaceAccessRequestApproved, PlaceAccessRequestDenied, HandoverProtocolCreated, HandoverCompleted, HandoverExpired, HandoverReminderDue.

Contracts / billing: ContractExpiringSoon, ContractPriceChanged, ContractProlonged (spec 077 — audit row + customer e-mail), ContractTerminated, ContractTerminatedDueToPaymentFailure, InvoiceCreated, RecurringPaymentEstablished, RecurringPaymentCharged, RecurringPaymentFailed, RecurringPaymentCancelled, RecurringPaymentAdvanceNoticeNeeded, TerminationNoticeRequested, PaymentDemandSent, ExternalPrepaymentEndingSoon, PaymentAmountMismatch, BankTransferAmountMismatch (FIO transfer paid wrong amount; carries bankTransactionId + order/contract + expected/received), ManualBillingPaymentRequested, ManualBillingPaymentOverdue, OnboardingPaymentReminderRequested, OnboardingDebtPaymentRequested, OnboardingDebtPaid (recorded by `Order::markDebtPaid()` when an onboarding debt clears via GoPay webhook or FIO cron → customer receipt + admin heads-up + Fakturoid debt invoice).

Fines: FineIssued, FinePaid, FinePaymentReminderRequested.

Admin notifications: OverdueDigestRequested.

Handlers (in `src/Event/`):
- Email side-effects: `Send*EmailHandler` (welcome, verification, password reset, order confirmation, signing link, contract ready/expiring/terminated/prolonged, handover request/reminder/completed, invoice, recurring-payment established/cancelled/failed/advance-notice + admin variants, manual-billing payment-requested / payment-overdue + admin variant, place access approved/denied/requested, place proposed, payment default, amount mismatch alert (`SendAmountMismatchAlertEmailHandler`), bank-transfer amount mismatch customer + admin (`SendBankTransferMismatch{Customer,Admin}EmailHandler` on `BankTransferAmountMismatch`), external-prepayment ending soon, termination notice + admin, payment demand + admin, overdue digest, onboarding payment reminder, debt payment request, debt paid receipt customer + admin (`SendOnboardingDebtPaid{,Admin}EmailHandler` on `OnboardingDebtPaid` — customer one issues + bundles the debt invoice via `InvoicingService::issueInvoiceForDebt`, marks it emailed to suppress the standalone invoice mail), fine issued/paid/reminder — `SendFinePaidEmailHandler` also issues + attaches the Fakturoid fine invoice, spec 081).
- Bookkeeping: `PersistContractPriceChangeHandler` (persists `ContractPriceChange` audit row on `ContractPriceChanged`), `PersistContractProlongationHandler` (persists `ContractProlongation` on `ContractProlonged`), `IssueInvoiceOnRecurringChargeHandler`, `RecordPaymentOnOrderPaidHandler`, `RecordPaymentOnRecurringChargeHandler`, `ReleaseStorageOnHandoverCompletedHandler`, `ForceReleaseStorageOnHandoverExpiredHandler`, `SendStorageAvailabilityWarningHandler`. First-payment invoice is issued synchronously by `SendRentalActivatedEmailHandler` so the PDF can be bundled into the post-payment e-mail; the standalone `SendInvoiceEmailHandler` is the fallback (also used by every recurring charge).
- Framework subscribers (not domain events): `DomainEventsSubscriber` (flushes recorded entity events via the messenger middleware), `SentryScopeResetSubscriber` (resets Sentry scope on kernel `REQUEST`).

## Enums

`UserRole`, `OrderStatus`, `StorageStatus`, `HandoverStatus`, `PlaceAccessRequestStatus`, `PlaceType`, `RequestStatus`, `TerminationReason`, `PaymentMethod` (incl. BANK_TRANSFER), `PaymentFrequency` (MONTHLY/YEARLY/ONE_TIME — locked at order completion, copied to Contract; YEARLY always implies MANUAL_RECURRING; ONE_TIME = whole rental paid upfront by bank transfer, spec 078), `SigningMethod` (DIGITAL/PHYSICAL), `AdvanceNoticeReason`, `EmailLogStatus`, `BillingMode` (ONE_TIME/AUTO_RECURRING/MANUAL_RECURRING — locked at order completion, copied to Contract), `StorageCodeUsageType` (USED/EXCLUDED — spec 082 lock-code exclusions), `FineType` (DIRTY_STORAGE/NON_RETURN/LATE_PAYMENT/CUSTOM — VOP Section IV contractual penalties with predefined amounts).

Removed (spec 076/078): `RentalType` — open-ended rentals are legacy-only, expressed as `Order.endDate === null`; `ExpectedDuration` — dropped with it.

## Forms (FormData + FormType pairs)

Registration, LandlordRegistration, RequestPasswordReset, ResetPassword, ChangePassword, Profile, BillingInfo, Place, PlaceProposal, PlaceStorageCodeConfig, Storage, StorageType, StorageUnavailability, Order, UserRole (admin), AdminUser, AdminUserPassword, AdminOnboarding (unified digital + migrate, spec 050), LandlordHandover, TenantHandover, PlatformSettings, Fine.

Address helper interface: `Form\Address\HasBillingAddress` — implemented by every FormData that owns a billing address (`billingStreet`/`billingCity`/`billingPostalCode` + `addressOverride` + `hasCompleteAddress()`); lets the address-validation/autocomplete UI bind to any of them generically.

## Repositories (`src/Repository/`)

Compose `EntityManagerInterface` only — never extend `ServiceEntityRepository`, never call `flush()` (exception: `EmailLogRepository`, audit-log writers commit out-of-band so the row survives a parent rollback).

User, Place, PlaceAccess, PlaceAccessRequest, PlaceChangeRequest, PlaceStorageCodeUsage, CreatePlaceRequest, Storage, StorageType, StoragePhoto, StorageTypePhoto, StorageUnavailability, Order (incl. `findUnpaidSignedOnboarding` for the spec 043 reminder cron), Contract, ContractPriceChange, ContractProlongation, ManualPaymentRequest, Fine, Invoice, SelfBillingInvoice, LandlordInvoiceSequence, Payment, BankAccountMapping, BankTransaction, PlatformSettings, HandoverProtocol, HandoverPhoto, AuditLog, EmailLog (+ `EmailLogFilter` value-object), OverdueDigestSent, OnboardingReminderSent, ResetPasswordRequest.

## Services (`src/Service/`)

- **Payment / GoPay**: `GoPay\GoPayClient`, `GoPay\GoPayApiClient`, `GoPay\GoPayException`, `GoPay\PaymentNotConfirmedException`, `RecurringPaymentCancelUrlGenerator`, `OrderStatusUrlGenerator`.
- **Payment / Bank transfer**: `Payment\FioClient` (FIO banka API), `Payment\QrPaymentGenerator` (SPD QR codes), `Payment\VariableSymbolGenerator` (CRC32-based 10-digit VS from UUID).
- **Order display**: `Order\OrderDisplayStatus`, `Order\OrderDisplayStatusCase`, `Order\OrderDisplayStatusResolver`, `Order\OrderStatusViewModel`, `Order\OrderStatusViewModelFactory`. `Order\OrderReferenceFormatter` — single source of truth for the canonical customer-facing order reference (`Y-md-UUID8`, equals the contract's `${CONTRACT_NUMBER}`); surfaced via `Twig\OrderReferenceExtension`. `OrderService` orchestrates higher-level order operations. `OrderEmailAttachments` + `OrderEmailAttachmentsService` bundle contract/invoice/map/VOP PDFs into outbound mail (falls back to `Contract.documentPath` paper PDF when `Order.hasSignature()` is false — migrate flow).
- **Customer billing situation (spec 043)**: `Order\CustomerBillingSituation` (the enum spine: GOPAY_FIRST_CHARGE / EXTERNALLY_PREPAID / FREE; `fromOrder(Order)` + `fromContract(Contract)` factories — free wins over prepaid). Feeds four content VOs read by signing/onboarding surfaces: `Order\SigningPriceViewModel` (signing page), `Order\SigningEmailContent` (signing-link email), `Order\CompletionPageViewModel` (signing complete page), `Order\RentalActivatedEmailContent` (rental activated email).
- **Onboarding**: `Onboarding\OnboardingReminderSchedule` (D+2 / D+5 calendar-day stage matcher for `app:send-onboarding-payment-reminders`), `Onboarding\DebtPaymentService` (onboarding debt GoPay/bank-transfer payment orchestration).
- **Invoicing / billing**: `Fakturoid\FakturoidClient`, `Fakturoid\FakturoidApiClient`, `Fakturoid\StaleFakturoidSubjectException`, `InvoicingService` (`issueInvoiceForOrder` / `issueInvoiceForRecurringPayment` / `issueInvoiceForDebt` / `issueInvoiceForFine` — debt via `FakturoidClient::createDebtInvoice`, fine via `createFineInvoice`, gross/`from_total_with_vat`), `SelfBillingService`, `Billing\RecurringAmountCalculator` (frequency-aware; reads `Contract::getEffectiveRecurringAmount()` + cadence-aware proration), `Billing\ManualBillingReminderSchedule` (per-stage cron offsets for `MANUAL_RECURRING` contracts).
- **Fines**: `Fine\FinePaymentUrlGenerator` (generates GoPay gateway + `/stav` return URLs for fine payment).
- **VOP generation**: `Vop\VopDocumentGenerator` (fills `${PRICELIST_URL}` / `${OPERATING_RULES_URL}` into `vop_template.docx` per order), `Vop\VopPdfStamper` (overlays customer signature; `$skipLastPages` excludes annex pages).
- **Overdue & contract risk**: `Overdue\OverdueChecker`, `AtRiskContractChecker`.
- **Operations dashboard**: `Operations\OperationsAlertsBuilder` (builds alert sections for `/portal/admin/operace` — pending handovers, expiring contracts, unsigned onboardings, ending prepayments).
- **Address validation / autocomplete**: `Address\AddressValidator` (interface) + `Address\PhotonAddressValidator` (Photon Komoot impl with HTTP cache + 3 s timeout; powers `/api/address/suggest` and `BillingInfoForm` validation). Result VOs in `Value\Address\` (`AddressSuggestion`, `AddressValidationResult`).
- **Handover signed links**: `Handover\HandoverUrlGenerator` (HMAC-signs `public_handover_view` URLs — mirrors `OrderStatusUrlGenerator`).
- **Place address rendering**: `Place\PlaceAddressFormatter` (single-line address, Google Maps navigation URL, fallback when no GPS); surfaced via `Twig\PlaceAddressExtension`.
- **Security voters / subscribers / listeners**: `Security\ContractVoter`, `Security\OrderVoter`, `Security\PlaceVoter`, `Security\StorageVoter`, `Security\StorageTypeVoter`, `Security\HandoverProtocolVoter`, `Security\DeactivatedUserChecker`, `Security\LoginSubscriber`, `Security\RecordLoginSubscriber`, `Security\PasswordConfirmation` (re-entered password check for "Nebezpečná zóna" destructive actions — used at the controller boundary next to voter checks), `Security\HandoverAccessDeniedListener` (kernel exception listener: turns `AccessDeniedException` on the three portal handover routes into a logout + redirect to `/login?_target_path=…`, so a wrong-account user re-authenticates instead of being bounced to home).
- **Identity**: `Identity\ProvideIdentity` (UUID v7), `Identity\RandomIdentityProvider` (prod), `tests/.../PredictableIdentityProvider`.
- **ARES lookup**: `AresService`, `AresLookup` (+ `Value\AresResult`, `Value\AresSubject`, `Value\AresAddress`).
- **Uploads / files**: `PlaceFileUploader`, `StoragePhotoUploader`, `StorageTypePhotoUploader`, `HandoverPhotoUploader`, `PublicFilesystem`, `SignatureStorage`.
- **Domain utilities**: `PriceCalculator`, `CommissionCalculator`, `ContractService`, `ContractDocumentGenerator`, `DocumentPdfConverter`, `StorageMapImageGenerator`, `StorageAssignment` (auto-assign prefers unengaged units — free in [today, ∞) — over engaged-but-free-in-window ones, spec 084), `StorageAvailabilityChecker` (single source of truth for window-aware availability — `isAvailable()` single + `availabilityForStorages()` bulk share one `decide()` overlap predicate over orders/contracts/manual blocks; the `Storage.status` column is display-only and must never gate a booking — spec 071), `StorageCodeGenerator`, `Storage\StorageOccupancyService`, `Storage\StorageStatusReconciler` (heals `storage.status` drift from live booking state; reuses `StorageOccupancyService::currentViews()`; run by `app:reconcile-storage-status`), `AuditLogger`, `AuditLogDescriptionRenderer`, `EmailLogger`.
- **Excel export**: `Excel\ExcelExporter`, `Excel\ExcelSheet`, `Excel\ExcelColumn`, `Excel\ExcelColumnType`. Drives every `*Export*Controller`.
- **Form helpers**: `Form\StorageChoiceBuilder`, `Form\EmailLogFilterFactory`.
- **Messenger**: `Messenger\HandlerFailureUnwrap` (mandatory at every dispatch site that catches handler exceptions — see `.claude/MESSENGER.md`).

## Payment frequency & pricing tiers (specs 045, 076, 077, 078)

- `PaymentFrequency` = MONTHLY | YEARLY | ONE_TIME; locked at order completion, copied to Contract.
- **Fixed-term only (spec 076)**: new orders always have a concrete endDate; card payment = AUTO_RECURRING monthly; an active contract blocks its storage open-endedly (availability guarantee) so the customer can always prolong. `Order::isUnlimited()` (`endDate === null`) survives only for legacy contracts.
- **Prolongation (spec 077)**: `Contract::prolong()` is the only way past endDate — records `ContractProlonged` (→ `ContractProlongation` audit row + customer e-mail). Customer CTA is the signed `/smlouva/{id}/prodlouzit` page; bank→card switch runs through `InitiateCardSetup` (ON_DEMAND setup charge, `pendingCardSetupPaymentId`, webhook completes the switch). `ProlongContractCommand.switchTo` handles card→bank inline; GoPay switch is the separate async flow.
- **Upfront ONE_TIME (spec 078)**: whole rental paid upfront by bank transfer, any duration ≥ 31 days (`WEEKLY_THRESHOLD_DAYS = 31`; `SHORT_TERM_THRESHOLD_DAYS = 180` picks the rate). Rentals > 12 months pay in yearly tranches (`PriceCalculator::MONTHS_PER_UPFRONT_TRANCHE = 12`); `paidThroughDate` tracks paid tranches and a billing anchor keeps tranche contracts inside `app:send-manual-billing-payment-requests`; fully-paid / ≤12-month upfront contracts (anchor NULL) sit outside every billing cron.
- Yearly tier (spec 045): `StorageType.defaultPricePerYear` (nullable, halere) + `Storage.pricePerYear` override; `Storage::getEffectivePricePerYear()` falls back to monthly × 12; `hasExplicitYearlyRate()` gates the YEARLY radio in admin UI. `PriceCalculator::YEARLY_THRESHOLD_DAYS = 360`; `resolveRateType()` + `isEligibleForYearly()` are the eligibility helpers. YEARLY always implies `BillingMode::MANUAL_RECURRING` (`OrderFormData::validatePaymentFrequency` + admin equivalents). GoPay 15 000 Kč ON_DEMAND cap (`MAX_RECURRING_PAYMENT_AMOUNT_IN_HALER`) does not apply — yearly is a one-shot charge per period, no token saved.
- `Contract::getBillingCadenceStep()` → `+1 month` or `+1 year`; consumed by billing crons and webhook reconciliation. `Contract::getBillingPeriodDays()` returns 30 vs 365 for proration. `Contract::getEffectiveRecurringAmount()` returns the cadence-appropriate amount.
- `daysUntilExternalPrepaymentEnds()` returns `null` for yearly and upfront-tranche contracts (their `paidThroughDate` isn't an external prepayment) so they don't trip the "Předplaceno externě" banner; `customer_billing_status.html.twig` has a dedicated "Platíte ročně" variant.
- MRR: yearly contracts are excluded from `mrrInHaler` (would inflate 12×); sibling `yrrInHaler` / `expectedYrrInHaler` tally yearly amounts (user list, admin places export, per-place "Očekávané YRR" tile).
- `PaymentSchedule.yearlyAmount` + `isYearly()` + `getYearlyMonthlyEquivalentInCzk()` power customer-facing "X Kč / měsíc (účtováno jednou ročně, Y Kč)" display.
- `CompleteOrderHandler` seeds the initial `nextBillingDate` for MANUAL_RECURRING contracts (cadence-aware).

## Middleware

- `Middleware\DispatchDomainEventsMiddleware` — flushes recorded entity events to the event bus on successful command-bus transaction.

## Twig (`src/Twig/`)

- Components: `AdminOnboardingForm` (Live Component — unified onboarding, spec 050; window-aware storage selection gated by the date-range `StorageAvailabilityChecker`, spec 071; "Nechat vybrat zákazníka" defers method+frequency to the customer, spec 088), `OnboardingPaymentChoiceForm` (Live Component — customer method+frequency choice on the deferred-onboarding signing step, spec 088), `BillingInfoForm`, `OrderForm` (Live Component — hosts the reactive order map that repaints on date/type change; storage availability is window-derived via `StorageAvailabilityChecker`, spec 071; manual pick limited to unengaged units, spec 084), `PlaceOccupancyMap` (Live Component — date-shifting occupancy canvas, spec 047), `RevenueChart`.
- Extensions: `BankTransactionExtension`, `FineExtension` (fine type labels, amount formatting), `OperationsExtension` (sidebar badge count for admin operations hub), `OrderReferenceExtension` (canonical order reference filter — see `Order\OrderReferenceFormatter`), `OverdueExtension` (severity badges / labels), `RoleLabelExtension`, `UploadExtension`, `PlaceAddressExtension` (`place_address`, `place_navigation_url`, `place_has_navigation`).

## Value objects (`src/Value/`)

`AresResult`, `AresSubject`, `AresAddress`, `Address\AddressSuggestion`, `Address\AddressValidationResult`, `FakturoidInvoice`, `FakturoidSubject`, `FioBankTransaction`, `GoPayPayment`, `GoPayPaymentStatus`, `OperationsAlertSummary`, `OverdueSummary`, `OverdueContractView`, `OverdueSeverity`, `PaymentSchedule`, `PaymentScheduleEntry`, `RentalSpan`, `RentalSpanKind`, `StorageAvailability` (spec 071 — `isAvailable` + window-derived `StorageStatus` from `StorageAvailabilityChecker::availabilityForStorages()`; NOT the mutable `Storage.status` column), `StorageRentalView`, `UserListCriteria` + `UserListRow` (free-text search criteria + enriched sortable row for the admin/landlord user list).

## Exceptions (`src/Exception/`)

Domain exceptions, most carrying `#[WithHttpStatus]`:

`UserAlreadyExists`, `UserNotFound`, `UnverifiedUser`, `InvalidCurrentPassword`, `PlaceNotFound`, `PlaceAccessNotFound`, `PlaceAccessAlreadyExists`, `PlaceAccessRequestNotFound`, `PlaceChangeRequestNotFound`, `CreatePlaceRequestNotFound`, `CreatePlaceRequestAlreadyProcessed`, `StorageNotFound`, `StorageTypeNotFound`, `StoragePhotoNotFound`, `StorageTypePhotoNotFound`, `StorageUnavailabilityNotFound`, `StorageCannotBeDeleted`, `StorageCannotBeReassigned`, `StorageHasActiveRental`, `NoStorageAvailable`, `InvalidStorageCode`, `StorageCodeRangeExhausted`, `OrderNotFound`, `ContractNotFound`, `InvoiceNotFound`, `SelfBillingInvoiceNotFound`, `HandoverProtocolNotFound`, `EmailLogNotFound`, `ManualPaymentRequestNotFound`, `NoPaymentsForPeriod`, `AresUnavailable`.

## Console commands (`src/Console/`, run via `bin/console`)

| Command | Purpose |
|---|---|
| `app:expire-orders` | Mark unpaid orders past their per-place expiration window as expired |
| `app:issue-missing-invoices` | Backstop: issue Fakturoid invoice for paid orders that ended up without one (15-min grace, avoids racing the synchronous path in `SendRentalActivatedEmailHandler`) |
| `app:process-recurring-payments` | Charge `AUTO_RECURRING` contracts due today via GoPay (records `RecurringPaymentCharged` / `RecurringPaymentFailed`) |
| `app:retry-failed-payments` | Retry recurring charges that previously failed (day 3 and day 7); termination is handled by `app:terminate-overdue-contracts` |
| `app:send-recurring-payment-advance-notice` | Email customer N days before next charge (≥6-month gap rule, Podmínky čl. V) |
| `app:send-manual-billing-payment-requests` | Per-cycle payment-request & overdue reminders for `MANUAL_RECURRING` contracts and outstanding upfront tranches (spec 078); idempotent via `ManualPaymentRequest.sentStages` |
| `app:send-external-prepayment-ending-soon` | Email customer when external-prepayment runway nearly used up |
| `app:send-overdue-digest-email` | Daily 08:00 Europe/Prague — one e-mail per admin when ≥1 overdue contract; idempotent via `OverdueDigestSent` |
| `app:send-onboarding-payment-reminders` | Daily — D+2 / D+5 payment-reminder e-mails to admin-onboarded GoPay customers who signed but never paid; idempotent via `OnboardingReminderSent` |
| `app:send-expiration-reminders` | Email customer ahead of fixed-term contract end |
| `app:send-fine-payment-reminders` | D+7 / D+14 reminders for unpaid fines; idempotent via stage tracking on `Fine` |
| `app:process-contract-terminations` | Apply scheduled terminations + emit `ContractTerminated` |
| `app:terminate-overdue-contracts` | Daily 12:30 Prague — terminate every active non-free contract with `nextBillingDate` ≥ `PlatformSettings.overdueTerminationDays` in the past (VOP čl. XI, all payment tracks) → `ContractTerminatedDueToPaymentFailure` |
| `app:process-handover-protocols` | Send handover requests/reminders, expire stale protocols |
| `app:reconcile-storage-status` | Hourly — recompute the denormalized `storage.status` from live bookings via `StorageStatusReconciler`, healing any drift |
| `app:generate-self-billing-invoices` | Issue monthly landlord self-billing invoices |
| `app:process-fio-transactions` | Poll FIO banka API and auto-match incoming bank transfer payments to orders/contracts |
| `app:generate-fixture-photos` | Dev-only: regenerate fixture image set |

## Templates

`templates/{base.html.twig, user/, portal/, admin/, public/, email/, form/, components/, macros/, partials/, documents/, bundles/}`.

## Fixtures (`fixtures/`)

UserFixtures, PlaceFixtures, StorageFixtures, StoragePhotoFixtures, StorageTypeFixtures, StorageTypePhotoFixtures, StorageUnavailabilityFixtures, OrderFixtures, ContractFixtures, InvoiceFixtures, OnboardingFixtures, PlaceAccessFixtures, PlaceAccessRequestFixtures, PlaceStorageCodeUsageFixtures, EmailLogFixtures, HandoverProtocolFixtures.

Test users: `admin@`, `landlord@`, `landlord2@`, `user@`, `tenant@`, `unverified@example.com`, password `password`.

Reference constants and golden IDs: `.claude/FIXTURES.md`.

## Compliance & docs

- Order / payment / consumer-facing legal text governed by `.claude/COMPLIANCE.md` (CZ "tlačítková novela", GoPay rules, VOP / Poučení / Podmínky opakovaných plateb). Submit button MUST read exactly `OBJEDNÁVÁM a zaplatím`; recurring-payment consent is its own checkbox; identification block on every order page; prices `vč. DPH`; card+3DS+GoPay logos at every payment surface.
- Customer-facing document inventory: `.claude/CUSTOMER_DOCUMENTS.md`. **VOP is dynamic** — legal master is `templates/documents/vop_template.docx`; `Vop\VopDocumentGenerator` resolves `${PRICELIST_URL}` / `${OPERATING_RULES_URL}`; `Vop\VopPdfStamper` overlays customer signature (`$skipLastPages` excludes annex pages — update in `config/services.php` if annex count changes); on-page consent modal (`templates/public/_terms_and_conditions_content.html.twig`) must stay in sync with DOCX wording.
- Domain narrative: `.claude/DOMAIN.md` / `.pdf`.
- Messenger gotchas (handler exception unwrapping, GoPay webhook architecture, failure-recording-outside-transaction): `.claude/MESSENGER.md`.

## Conventions reminder
- `declare(strict_types=1);` everywhere; `final readonly` for commands/events/DTOs.
- Repositories use `EntityManager` composition, never extend `ServiceEntityRepository`, never call `flush()` (audit-log writers are the documented exception; every manual `flush()` needs an inline justification comment — see CLAUDE.md).
- Writes are silently LOST outside the messenger envelope — never persist/mutate after a `dispatch()` returns; route mutations through the command bus (CLAUDE.md + `.claude/MESSENGER.md` §5).
- Single-action controllers (`__invoke()`); route at class level.
- Entities use property hooks (PHP 8.4+ syntax); `private(set)` for ctor params, `public private(set)` for updatable; UUIDs come from `ProvideIdentity`.
- Tests: MockClock fixed at `2025-06-15 12:00:00 UTC`. Prefer fixtures over fabricated data. `composer quality` does NOT run integration tests — run full `composer test` for controller/template/form changes.
- Czech UI text requires full diacritics.
- Turbo is disabled globally; opt-in with `data-turbo="true"`.
- Logging exceptions: `['exception' => $e]`, never `$e->getMessage()`.
- Migrations: always generate via `make:migration` / `doctrine:migrations:diff` — never handwrite.

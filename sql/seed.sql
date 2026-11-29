-- =============================================================================
-- VeroBox Rewards - Development-Only Seed Data
-- =============================================================================
-- IMPORTANT:
-- 1. All accounts, hashes, and sample codes below are STRICTLY FOR LOCAL DEV.
-- 2. Password hashes were generated using PHP password_hash(..., PASSWORD_DEFAULT).
-- 3. No usable raw production claim codes are seeded. Seeded product_codes
--    represent historical claimed/voided development records following Task 2
--    HMAC-SHA256 + AES-256-GCM formatting rules.
-- 4. See docs/DATABASE_SETUP.md for development login credentials.
-- =============================================================================

USE `verobox_rewards`;

SET NAMES utf8mb4;

START TRANSACTION;

-- -----------------------------------------------------------------------------
-- 1. Users (1 Admin + 4 Customers)
--    Dev Admin password   : AdminDev!2026
--    Dev Customer password: CustomerDev!2026
-- -----------------------------------------------------------------------------
INSERT INTO `users`
    (`id`, `full_name`, `email`, `phone`, `password_hash`, `role`, `points_balance`, `lifetime_points`, `status`, `last_login_at`, `created_at`)
VALUES
    (1, 'Rajesh Patel (Factory Owner)', 'admin@verobox-dev.local', '+91-9000000001', '$2y$10$eKYGEYRcvdLquYB.jvfDkuGq7ikz34cQjtsPxXqJocjwGKmfeNFJO', 'admin', 0, 0, 'active', '2026-11-29 09:00:00', '2026-10-01 09:00:00'),
    (2, 'Ananya Sharma', 'ananya.sharma@verobox-dev.local', '+91-9000000002', '$2y$10$CfFseMmrEYfn8n7zlwvi5.hTpuf.mwrCRrv2tXmurfycMor1xyp4m', 'customer', 250, 500, 'active', '2026-11-28 18:30:00', '2026-10-10 11:15:00'),
    (3, 'Rohan Verma', 'rohan.verma@verobox-dev.local', '+91-9000000003', '$2y$10$Wst94aRlVDVhis5/ZF7wiuIpE5M9qV5F5eGCQRds1/flBrW.JY/Fq', 'customer', 100, 250, 'active', '2026-11-27 14:20:00', '2026-10-15 16:40:00'),
    (4, 'Meera Nair', 'meera.nair@verobox-dev.local', '+91-9000000004', '$2y$10$5GmkM4IE/fZWfKkuWYlQKeH31Yw5Dhrbs4FC.3lSqCHjwHu3FxeVK', 'customer', 0, 0, 'active', '2026-11-29 10:15:00', '2026-11-20 12:00:00'),
    (5, 'Vikram Rao', 'vikram.flagged@verobox-dev.local', '+91-9000000005', '$2y$10$5u5Gkq2DuUmSsH1rTBbvxePX4JsLO5qaMj6I9kpFuagpdS7AZybie', 'customer', 0, 0, 'suspended', '2026-11-25 22:10:00', '2026-11-18 10:05:00');

-- -----------------------------------------------------------------------------
-- 2. Products (6 Boxed Factory Products across 4 Categories)
-- -----------------------------------------------------------------------------
INSERT INTO `products`
    (`id`, `sku`, `name`, `category`, `description`, `unit_mrp`, `points_value`, `box_spec`, `requires_receipt`, `is_active`)
VALUES
    (1, 'VBX-SKU-101', 'VeroShield Waterproof Coat 4L', 'Coatings & Sealants', 'Elastomeric exterior waterproofing coating packed in tamper-sealed 4L factory box.', 1250.00, 100, '4L Tin in Sealed Box', 0, 1),
    (2, 'VBX-SKU-102', 'VeroSeal Ceramic Tile Grout 5kg', 'Coatings & Sealants', 'Polymer-modified stain-resistant tile grout in moisture-proof box.', 680.00, 50, '5kg Box', 0, 1),
    (3, 'VBX-SKU-201', 'BondTitan Epoxy Structural Pack', 'Industrial Adhesives', 'High-strength two-part structural epoxy kit; requires receipt verification.', 2490.00, 250, '2x1kg Twin-Pack Box', 1, 1),
    (4, 'VBX-SKU-202', 'QuickGrip Wood & Laminate 2L', 'Industrial Adhesives', 'Fast-setting PVA carpenter adhesive in retail carton.', 540.00, 40, '2L Boxed Bottle', 0, 1),
    (5, 'VBX-SKU-301', 'VeroGuard Pro Safety Helmet Box', 'Safety Equipment', 'IS-certified industrial ABS helmet with ratchet suspension in individual retail box.', 1499.00, 150, '1 Unit Box', 0, 1),
    (6, 'VBX-SKU-401', 'Precision Diamond Blade Twin-Box', 'Tool Accessories', 'Laser-welded segmented cutting blades; high-value SKU requiring receipt review.', 3200.00, 300, '2-Blade Hard Box', 1, 1);

-- -----------------------------------------------------------------------------
-- 3. Manufacturing Batches (5 Batches: 4 Active, 1 Recalled)
-- -----------------------------------------------------------------------------
INSERT INTO `batches`
    (`id`, `batch_code`, `product_id`, `total_codes`, `points_per_code`, `manufactured_date`, `expires_at`, `status`, `notes`, `created_by`)
VALUES
    (1, 'BATCH-2026-001', 1, 200, 100, '2026-10-01', '2027-10-01', 'active', 'October factory run for VeroShield 4L boxes.', 1),
    (2, 'BATCH-2026-002', 3, 100, 250, '2026-10-05', '2027-10-05', 'active', 'High-value BondTitan epoxy batch with receipt inspection.', 1),
    (3, 'BATCH-2026-003', 5, 150, 150, '2026-10-12', '2028-10-12', 'active', 'Q4 Safety Helmet distribution run.', 1),
    (4, 'BATCH-2026-004', 6, 75,  300, '2026-11-01', '2027-11-01', 'active', 'Precision Diamond Blade Twin-Box initial release.', 1),
    (5, 'BATCH-2026-RCL', 2, 50,  50,  '2026-09-15', '2027-09-15', 'recalled', 'Sticker roll #14 misplaced in warehouse; batch recalled for safety.', 1);

-- -----------------------------------------------------------------------------
-- 4. Product Codes (DEV-ONLY historical claimed & voided sample rows)
--    No usable unclaimed production codes are exposed in seed data.
-- -----------------------------------------------------------------------------
INSERT INTO `product_codes`
    (`id`, `batch_id`, `code_hash`, `code_encrypted`, `code_last4`, `status`, `claimed_by`, `claimed_at`)
VALUES
    (1, 1, '510d8ea2d3c23b7ecc3996a1b50b5f9c69e3ccea261ab6a14b27c9bfcf3afc23', 'v1:gc4oQvqT5M41nfNE:5FPBC1AIi1Gz+XOW43uQ9A==:8B3t8xfAAFZstgv4BIbS', 'MWDV', 'claimed', 2, '2026-10-12 14:10:00'),
    (2, 2, '334a9e5af174f8096b32496ed13e3ade7cb72e425b1831e772a95637d2e0336f', 'v1:jW+ks8UKjs9I5JOS:sRPHvweuC/vu+XElWcKW4A==:5gYiy+OqwDJxY1mlxb3e', 'ERU7', 'claimed', 2, '2026-10-20 11:05:00'),
    (3, 3, 'e3de19aa39763e1f585e0dc6e8dd7a37deedbbf828f21150cb4950e65ff5a220', 'v1:0MTBcEtM16LcmNEh:AITmPGj4tRnVv/T1NtiETw==:czNTChletEJ+OYzjOftR', '8UZ3', 'claimed', 2, '2026-11-05 16:45:00'),
    (4, 1, '914ff54852af68e35a41f4f791b136582b1fc12486931b1741a0895939943a99', 'v1:qaFaqdYfgCKAmZWy:51k+VhVZB7SxtZXVbtf/Cg==:kYpU1w+fima4w05wr5yo', 'GMWQ', 'claimed', 3, '2026-10-18 12:30:00'),
    (5, 3, '29fb7f935c31efc0def96de5d85eb131b79c1bae1de13e93b23243f42fdc638f', 'v1:SIcJ1M0Frnmav2Y2:WeZN5qVLKptAqKQSuYbyzA==:5utehf1lUkhcsPwtsLDE', 'GH59', 'claimed', 3, '2026-11-08 17:15:00'),
    (6, 4, '0124f1f437c169fdc155270a3d56a5fe0d364c93e5b899417832f7f6f2bec497', 'v1:bBJ3sePapdzD/2w1:VYz1Js7HCNXb/SOHETP/oA==:Kzs5sf3/ITgVSGUIgJoS', 'JEX6', 'claimed', 4, '2026-11-29 10:20:00'),
    (7, 5, 'ae19e3e13c4616b5a0214ef1659ac4060d879dfdd7316e287f520576777eaa20', 'v1:uiqqW8MwcPPN2qWN:Y8WW+dcCitIuVocVftjQMA==:tOY6p9xRE8BcR+ywRCEB', 'BU3B', 'voided', NULL, NULL),
    (8, 5, 'b7411783bad615ed7bf21e82318804524d9bb306dd2686f4ce647feb4e6dee3f', 'v1:yTSUGk8qSkXQTfbf:UzKLNKPFUq35ORvS/fVPaA==:+prgCYS1kV9gkCqQPvJ7', '5RNY', 'voided', NULL, NULL);

-- -----------------------------------------------------------------------------
-- 5. Purchase Claims (5 Approved, 1 Pending Admin Receipt Review)
--    Claim #6 (Meera) has verification_status = 'pending_review' -> 0 pts in ledger!
-- -----------------------------------------------------------------------------
INSERT INTO `purchase_claims`
    (`id`, `code_id`, `user_id`, `product_id`, `batch_id`, `points_awarded`, `verification_status`, `retailer_name`, `purchase_date`, `declared_purchase_amount`, `receipt_path`, `claim_source`, `ip_address`, `reviewed_by`, `reviewed_at`, `review_notes`, `created_at`)
VALUES
    (1, 1, 2, 1, 1, 100, 'approved', 'BuildMart Hardware, Pune', '2026-10-12', 1250.00, NULL, 'web_manual', '127.0.0.1', NULL, NULL, NULL, '2026-10-12 14:10:00'),
    (2, 2, 2, 3, 2, 250, 'approved', 'Apex Industrial Supplies', '2026-10-19', 2490.00, 'dev_sample_approved_rcpt_2.jpg', 'qr_link', '127.0.0.1', 1, '2026-10-20 15:00:00', 'Invoice #INV-8841 verified against dealer bill.', '2026-10-20 11:05:00'),
    (3, 3, 2, 5, 3, 150, 'approved', 'Metro Safety Depot', '2026-11-05', 1499.00, NULL, 'web_manual', '127.0.0.1', NULL, NULL, NULL, '2026-11-05 16:45:00'),
    (4, 4, 3, 1, 1, 100, 'approved', 'Shree Ganesh Traders', '2026-10-18', 1220.00, NULL, 'qr_link', '127.0.0.1', NULL, NULL, NULL, '2026-10-18 12:30:00'),
    (5, 5, 3, 5, 3, 150, 'approved', 'City Hardware Mart', '2026-11-08', 1499.00, NULL, 'web_manual', '127.0.0.1', NULL, NULL, NULL, '2026-11-08 17:15:00'),
    (6, 6, 4, 6, 4, 300, 'pending_review', 'Modern Tools Emporium', '2026-11-28', 3200.00, 'dev_sample_pending_rcpt_6.jpg', 'web_manual', '127.0.0.1', NULL, NULL, NULL, '2026-11-29 10:20:00');

-- -----------------------------------------------------------------------------
-- 6. Rewards Catalog (6 Rewards across all 4 categories)
-- -----------------------------------------------------------------------------
INSERT INTO `rewards`
    (`id`, `title`, `category`, `description`, `monetary_value`, `points_cost`, `stock_quantity`, `image_url`, `is_active`)
VALUES
    (1, 'VeroBox Heavy-Duty Contractor Gloves', 'merchandise', 'Cut-resistant industrial work gloves with factory branding.', 199.00, 150, 39, NULL, 1),
    (2, 'Rs. 250 Hardware Partner Voucher', 'voucher', 'Digital gift voucher redeemable across authorized hardware dealers.', 250.00, 250, 99, NULL, 1),
    (3, 'Rs. 500 Direct Cashback Credit', 'cashback', 'Verified cashback settlement processed by factory finance team.', 500.00, 500, 50, NULL, 1),
    (4, 'VeroBox Contractor Utility Jacket', 'merchandise', 'Reflective multi-pocket site jacket for repeat trade buyers.', 1299.00, 800, 20, NULL, 1),
    (5, 'Factory Starter Bundle (2x Ceramic Grout)', 'product_bundle', 'Two 5kg boxes of VeroSeal Ceramic Tile Grout shipped directly.', 1360.00, 1200, 15, NULL, 1),
    (6, 'Rs. 2,500 Platinum Tool Voucher', 'voucher', 'High-value equipment voucher for top-tier loyal contractors.', 2500.00, 2500, 10, NULL, 1);

-- -----------------------------------------------------------------------------
-- 7. Redemptions (1 Completed, 1 Rejected/Refunded, 1 Pending)
-- -----------------------------------------------------------------------------
INSERT INTO `redemptions`
    (`id`, `redemption_ref`, `user_id`, `reward_id`, `quantity`, `points_spent`, `delivery_info`, `status`, `admin_notes`, `processed_by`, `processed_at`, `created_at`)
VALUES
    (1, 'RDM-2026-0001', 2, 2, 1, 250, 'Email voucher delivery: ananya.sharma@verobox-dev.local', 'completed', 'Issued voucher #HWV-99210.', 1, '2026-11-06 10:00:00', '2026-11-06 09:15:00'),
    (2, 'RDM-2026-0002', 3, 1, 1, 150, 'Plot 12, Industrial Area (Incomplete pin code)', 'rejected', 'Incomplete shipping address; points refunded automatically.', 1, '2026-11-10 11:30:00', '2026-11-09 18:00:00'),
    (3, 'RDM-2026-0003', 3, 1, 1, 150, 'Plot 12, Sector 4, Nashik - 422001, Phone: +91-9000000003', 'pending', NULL, NULL, NULL, '2026-11-27 14:25:00');

-- -----------------------------------------------------------------------------
-- 8. Points Ledger (Immutable trail reconciling 100% with users.points_balance)
--    Notice Claim #6 (pending_review) has NO ledger entry yet.
-- -----------------------------------------------------------------------------
INSERT INTO `points_ledger`
    (`id`, `user_id`, `entry_type`, `points_delta`, `balance_before`, `balance_after`, `reference_type`, `reference_id`, `reference_key`, `note`, `created_by`, `created_at`)
VALUES
    (1, 2, 'earn_purchase',      100,   0, 100, 'claim',      '1', 'earn_purchase:claim:1',      'Box verified for VeroShield Waterproof Coat 4L (Code ...MWDV)', 2, '2026-10-12 14:10:00'),
    (2, 2, 'earn_purchase',      250, 100, 350, 'claim',      '2', 'earn_purchase:claim:2',      'Admin approved receipt for BondTitan Epoxy Pack (Code ...ERU7)', 1, '2026-10-20 15:00:00'),
    (3, 2, 'earn_purchase',      150, 350, 500, 'claim',      '3', 'earn_purchase:claim:3',      'Box verified for VeroGuard Pro Safety Helmet Box (Code ...8UZ3)', 2, '2026-11-05 16:45:00'),
    (4, 2, 'redeem_reward',     -250, 500, 250, 'redemption', '1', 'redeem_reward:redemption:1', 'Redeemed Rs. 250 Hardware Partner Voucher (RDM-2026-0001)', 2, '2026-11-06 09:15:00'),
    (5, 3, 'earn_purchase',      100,   0, 100, 'claim',      '4', 'earn_purchase:claim:4',      'Box verified for VeroShield Waterproof Coat 4L (Code ...GMWQ)', 3, '2026-10-18 12:30:00'),
    (6, 3, 'earn_purchase',      150, 100, 250, 'claim',      '5', 'earn_purchase:claim:5',      'Box verified for VeroGuard Pro Safety Helmet Box (Code ...GH59)', 3, '2026-11-08 17:15:00'),
    (7, 3, 'redeem_reward',     -150, 250, 100, 'redemption', '2', 'redeem_reward:redemption:2', 'Redeemed VeroBox Heavy-Duty Contractor Gloves (RDM-2026-0002)', 3, '2026-11-09 18:00:00'),
    (8, 3, 'refund_redemption',  150, 100, 250, 'redemption', '2', 'refund_redemption:redemption:2', 'Refunded points for rejected redemption RDM-2026-0002', 1, '2026-11-10 11:30:00'),
    (9, 3, 'redeem_reward',     -150, 250, 100, 'redemption', '3', 'redeem_reward:redemption:3', 'Redeemed VeroBox Heavy-Duty Contractor Gloves (RDM-2026-0003)', 3, '2026-11-27 14:25:00');

-- Sync seeded approved claims 1..5 with their existing points_ledger credits
UPDATE `purchase_claims` pc
INNER JOIN `points_ledger` pl
    ON pl.`reference_type` = 'claim'
   AND pl.`entry_type` = 'earn_purchase'
   AND pl.`reference_id` = (CAST(pc.`id` AS CHAR) COLLATE utf8mb4_unicode_ci)
SET pc.`points_credited`    = pl.`points_delta`,
    pc.`points_status`      = 'credited',
    pc.`points_credited_at` = pl.`created_at`,
    pc.`points_ledger_id`   = pl.`id`
WHERE pc.`verification_status` = 'approved';

-- -----------------------------------------------------------------------------
-- 9. Claim Attempts (Sample telemetry: successes + brute-force + collision)
-- -----------------------------------------------------------------------------
INSERT INTO `claim_attempts`
    (`id`, `user_id`, `ip_address`, `submitted_code_masked`, `outcome`, `details`, `created_at`)
VALUES
    (1, 2, '127.0.0.1', 'VBX-****-****-MWDV', 'success', 'Instant verification approved', '2026-10-12 14:10:00'),
    (2, 5, '127.0.0.1', 'VBX-****-****-FAKE', 'invalid_format', 'Checksum mismatch', '2026-11-25 22:01:00'),
    (3, 5, '127.0.0.1', 'VBX-****-****-99ZZ', 'not_found', 'Code hash not found', '2026-11-25 22:02:10'),
    (4, 5, '127.0.0.1', 'VBX-****-****-88YY', 'not_found', 'Code hash not found', '2026-11-25 22:03:05'),
    (5, 5, '127.0.0.1', 'VBX-****-****-77XX', 'not_found', 'Code hash not found', '2026-11-25 22:04:20'),
    (6, 5, '127.0.0.1', 'VBX-****-****-MWDV', 'already_claimed', 'Attempted claim on code owned by another user', '2026-11-25 22:05:30'),
    (7, 5, '127.0.0.1', 'VBX-****-****-66WW', 'rate_limited', 'Blocked for 15 minutes after 5 failed attempts', '2026-11-25 22:06:00'),
    (8, 3, '127.0.0.1', 'VBX-****-****-BU3B', 'batch_inactive', 'Code belongs to recalled batch BATCH-2026-RCL', '2026-11-26 11:12:00');

-- -----------------------------------------------------------------------------
-- 10. Fraud Alerts (1 Resolved Brute-Force, 1 Open Recalled-Batch / Collision)
-- -----------------------------------------------------------------------------
INSERT INTO `fraud_alerts`
    (`id`, `user_id`, `code_id`, `alert_type`, `severity`, `description`, `ip_address`, `status`, `resolved_by`, `resolved_at`, `resolution_notes`, `created_at`)
VALUES
    (1, 5, 1, 'brute_force', 'high', 'User exceeded 5 failed attempts in 15 minutes including a duplicate code collision.', '127.0.0.1', 'resolved', 1, '2026-11-25 22:30:00', 'Account suspended after confirmed automated code-guessing pattern.', '2026-11-25 22:06:05'),
    (2, 3, 7, 'duplicate_collision', 'low', 'Customer attempted to claim a voided code from recalled batch BATCH-2026-RCL.', '127.0.0.1', 'open', NULL, NULL, NULL, '2026-11-26 11:12:05');

-- -----------------------------------------------------------------------------
-- 11. Audit Logs (Administrative accountability records)
-- -----------------------------------------------------------------------------
INSERT INTO `audit_logs`
    (`id`, `admin_id`, `action`, `target_type`, `target_id`, `details`, `ip_address`, `created_at`)
VALUES
    (1, 1, 'recall_batch', 'batch', '5', 'Recalled BATCH-2026-RCL and voided unprinted/missing sticker codes.', '127.0.0.1', '2026-10-02 10:00:00'),
    (2, 1, 'approve_receipt_claim', 'purchase_claim', '2', 'Approved receipt proof for Claim #2; credited 250 pts to user #2.', '127.0.0.1', '2026-10-20 15:00:00'),
    (3, 1, 'reject_redemption', 'redemption', '2', 'Rejected redemption RDM-2026-0002 due to incomplete address and refunded 150 pts.', '127.0.0.1', '2026-11-10 11:30:00'),
    (4, 1, 'suspend_user', 'user', '5', 'Suspended vikram.flagged@verobox-dev.local following brute-force fraud alert #1.', '127.0.0.1', '2026-11-25 22:30:00');

COMMIT;

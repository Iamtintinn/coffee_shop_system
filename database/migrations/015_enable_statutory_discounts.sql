USE coffee_shop_db;

UPDATE discounts
SET type = 'percentage',
    value = 20.00,
    minimum_purchase = 0.00,
    maximum_discount_amount = NULL,
    usage_limit = NULL,
    applicability = 'all',
    status = 'active',
    tax_treatment = 'statutory_vat_exempt',
    eligibility_rules_confirmed = 1,
    requires_verified_customer = 1
WHERE category IN ('senior', 'pwd')
  AND UPPER(code) IN ('SENIOR', 'PWD')
  AND value <= 0
  AND status = 'inactive';

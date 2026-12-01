USE coffee_shop_db;

UPDATE discounts
SET type = 'percentage',
    value = CASE category
        WHEN 'student' THEN 10.00
        WHEN 'employee' THEN 20.00
    END,
    minimum_purchase = 0.00,
    maximum_discount_amount = NULL,
    usage_limit = NULL,
    applicability = 'all',
    status = 'inactive',
    tax_treatment = 'standard',
    eligibility_rules_confirmed = 0,
    requires_verified_customer = 1
WHERE (category = 'student' AND UPPER(code) = 'STUDENT')
   OR (category = 'employee' AND UPPER(code) = 'EMPLOYEE');

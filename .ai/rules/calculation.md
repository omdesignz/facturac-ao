---
paths:
  - 'app/Fiscal/Calculation/**'
---

# Calculation

## Calculate VAT before reducing the line net to cents
The AGT tax base is discounted unit price at six decimals multiplied by quantity at four decimals. Round VAT upward to cents from that exact ten-decimal product; deriving VAT from the already truncated/rounded net loses a cent. Fresh fractional/discount sandbox issuance passed after this correction. Issuance must reject any line whose net truncates to zero before allocating a number.

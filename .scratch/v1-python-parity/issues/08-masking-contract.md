# Masking contract

Type: grilling
Status: open
Blocked by: 01

## Question

What is the masking hook's contract, mirroring the Python SDK's `mask`? Decide what it receives (input, output, metadata, schemas), its signature and how it is registered, how it relates to content capture (only runs when capture is on? also on metadata when off?), and what happens when the mask itself throws. A failing mask must never leak unmasked content.

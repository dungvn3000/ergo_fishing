# TODO

- [ ] **ErgoPay (EIP-20) for Ergo Mobile Wallet.** Mobile has no Nautilus connector, so today phones cannot play.
  - Connect: an ErgoPay address request (`ergopay://…/api/ergopay/address/#P2PK_ADDRESS#`), remember the address in the page.
  - Cast: the page still makes the salt and keeps it (only saltHash leaves it); the server builds the bait tx from address +
    bait + saltHash and serves it as a reduced tx; the page shows a QR / `ergopay://` link and polls until the bait is seen.
  - Cancel and take-all: same flow, reduced tx of spendTx. Claim needs no signature: the server already claims once it has the salt.
  - Open question: how the server serializes a reduced tx (ErgoPay sends a ReducedTransaction, the player signs it on the phone);
    check what the current PHP / Fleet stack can do, or a small ergo-lib helper.

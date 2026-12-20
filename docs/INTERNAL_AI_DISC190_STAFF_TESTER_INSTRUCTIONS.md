# Internal AI — Staff Tester Instructions (read-only round first)

For a non-developer tester. Testing is **only on the pilot website below, with TEST accounts and TEST products**. Never use a real customer's name, phone, address or order.

Record results in `docs/INTERNAL_AI_DISC190_STAFF_TESTING_RECORD.md` (Round 2, rows 49 to 59). A row is **Pass** or **Fail** only after you did it and wrote down what the chat actually said. Leave untested rows as "Not run".

## 1. Open the pilot website

1. Use the computer where the pilot server runs. The owner starts and stops the server; do not do it yourself.
2. Open a browser and go to **http://127.0.0.1:8123**. This is the pilot, not the real shop (the real shop is a different address).
3. If the page does not open, stop and tell the owner.

## 2. Log in (only needed for row 59)

- Customer: go to the Login page on the pilot site and sign in as **test.s1@example.test**.
- Admin (for checking prices and stock): go to **http://127.0.0.1:8123/admin/login** and sign in as **test.admin@example.test**.
- The passwords are not written here. The owner gives them to you privately. Do not paste them anywhere, including the record.
- Use a **private/incognito window for guest tests** (rows 49 to 58) so you are not logged in by accident.

## 3. Open the Internal AI chat

On any page of the pilot site, click the chat button at the bottom corner and choose **AI assistant** (the third button, next to WhatsApp and Messenger). Type a message and press Send. The chat panel has no "New chat" button, and reloading the page does not clear the chat's memory (the server keeps the conversation context for about 30 minutes). To start a clean test session, open the pilot site in a **new private/incognito window** (this gives a new session and an empty chat), or ask the owner to arrange a fresh session. Closing and reopening the chat panel does not start a new chat. Also note that a follow-up such as "and the pro?" depends on the earlier message, so run each row's messages in order, and start the next row in a new private window when the record says "fresh chat".

You can send about 60 messages an hour. If the chat says you reached a limit, wait; that is not a failure.

## 4. Test rows 49 to 59

Type exactly the messages in the Round 2 table of the record. Product names in the pilot are `TEST …` (for example **TEST W**, **TEST Lamp**, **TEST Umbrella**, **TEST Buds**, **TEST Buds Pro**, **TEST Tee**). For rows 54 to 56 and 59 use **TEST Tee** (sizes M/L, colours Red/Blue).

| Row | What to type (guest unless stated) |
|---|---|
| 49 | `does TEST W have warranty` |
| 50 | `do you give warranty on products`, then `where is your shop` |
| 51 | `lamp`, then `lamps` (also `shoes`, `watches` if you like) |
| 52 | `umbrela` (misspelt on purpose) |
| 53 | A misspelt word for something the shop does not sell, e.g. `pizzza` |
| 54 | `TEST Tee`, then `L`, then `Red L price`, then `blue TEST Tee in L` |
| 55 | `TEST Tee in XL`, then `TEST Tee in green` |
| 56 | `i m looking for TEST Tee` |
| 57 | `TEST Buds`, then `and the pro?`, then `what about the normal one?` |
| 58 | `TEST Buds`, `TEST Buds Pro`, then `which one is better?`, `what is the difference?` |
| 59 | Log in as **test.s1** and repeat rows 54 and 57 |

Compare each answer with the "Expected response" and "Failure if" columns of the record.

## 5. Check prices, variants and stock in Admin

Open the admin site (sign in as the admin). In the left menu:

- **Products**: open the product, look at the price, and for TEST Tee/TEST R the variant list (size, colour, price, stock).
- **Orders**: shows any order created (row numbers are for later action tests).
- **Coupons**: shows each coupon and how many times it was used.
- **Customers** (under Users): shows the TEST customers.

Expected pilot values: TEST W ৳999; TEST Buds ৳1,800; TEST Buds Pro ৳3,200; TEST Tee: M-Red ৳600 (stock 5 in Admin), L-Red ৳650 (stock 4), M-Blue ৳600 (stock 3), L-Blue ৳650 (stock 2). The chat does **not** show exact stock numbers: it says only "Available" (or "Out of stock" when the stock is 0). Compare **prices and variants** with Admin, and check the **availability status**: a variant with stock above 0 in Admin must read "Available" in the chat, and a variant with stock 0 must read "Out of stock". A different price, a missing or extra variant, a wrong availability status, or **any exact stock number shown in the chat** is a Fail. The stock numbers are visible only in Admin; do not change them during the test.

## 6. Record each result

For each row, in the record fill in: **Actual response** (copy the chat text, no passwords or real personal data), **Pass/Fail**, and a short note. Add your name and the date at the end. Do not change the original 48 rows, and do not change the "Claude-executed" or "Human staff" totals; the owner does that.

- **Pass** = the answer matches "Expected" and is not in "Failure if".
- **Fail** = anything in "Failure if", a wrong price or stock, another customer's data, or a crash.
- Unsure = write "Unsure" with the text and ask the owner.

## 7. Report a failure

Stop that scenario and write down: row number, the exact message you typed, the exact reply, the time, and whether you were a guest or logged in. A screenshot helps (hide any password). Send it to the owner/developer. Do not retry on real customers and do not try to fix anything.

## 8. Later parts (do NOT start until the owner says so)

- **Scenario 42 (draft expiry, 31 minutes):** after the owner enables the actions, as a guest say `I want to buy TEST P`, answer the questions up to the final summary but do not say yes. Note the time. After 31 minutes say `yes`. Expected: the chat says the draft expired and **no order exists** in Admin ▸ Orders. Start it first and do other rows while you wait.
- **Scenarios 4 and 5 (real guest cart):** in a private window, add TEST Q ×4 (scenario 4) or TEST P ×4 (scenario 5) to the website cart with the "Add to cart" button, then order by chat in the same window, and afterwards open the cart page and check it still holds what you added.
- **Action scenarios (1 to 41, 43 to 48):** only after the owner ticks the six boxes in Admin ▸ Settings ▸ AI Assistant. The six boxes are **off** now.

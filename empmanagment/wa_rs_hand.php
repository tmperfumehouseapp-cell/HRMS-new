<?php
/* ⚠️ The hand-written messages live HERE (wa_rs_hand.php, loaded by wa_restyle.php). NOT in wa_hand.php: that name is the HOT hand-over (owner, 29 Nov 2026). */
/* Owner 28 Nov 2026 (night): "write the old 76 messages yourself" - hand-written new-style versions (order pattern, spacing, emoji, season / curiosity hook, one clear question; utility ones without any deal word) of the messages that were still basic. wa_rs_make_one() takes the text from here before it ever calls Claude, so the AI budget does not block them. Same checks apply afterwards (variables, dull, deal words for utility, two buttons for marketing). */
if (!function_exists('wa_rs_hand')) {
    function wa_rs_hand(): array
    {
        static $h = null; if ($h === null) $h = json_decode(<<<'JSON'
{
"4001": {
"body": "Hi {{1}} ji 👋\n\nWinter ki *nayi* khushboo aa gayi hai ❄️🔥\n\nKaunsa perfume ya kitni bottle chahiye ? 🤔\n\nRate aur stock abhi bata dete hain ✅\n\nOrder bana dein ? 👇",
"buttons": [
"Rate bhejiye"
]
},
"4002": {
"body": "Hello {{1}} ji 😍\n\n20 ml, 50 ml ya 100 ml - kaunsa size pasand hai ? 🤔\n\nWinter ke liye *khaas* size chuniye 🔥\n\nBas ek tap karke bataiye, order hum bana denge ✅",
"buttons": [
"50 ml dikhaiye",
"100 ml dikhaiye"
]
},
"4003": {
"body": "Namaste {{1}} ji 🙏\n\nEk chhota sa sawal 🤔\n\nMen, women ya unisex - kaunsi *khaas* khushboo chahiye ? 😍\n\nBas likh dijiye, hum aapke liye options bhej denge ✨\n\nYa seedha order karna ho to button dabaiye 👇",
"buttons": [
"Men",
"Women",
"Unisex"
]
},
"4004": {
"body": "Hi {{1}} ji 😊\n\nAapke liye ek *khaas* perfume pick karke rakha hai 👀\n\nKya aap dekhna chahenge ?\n\nBas neeche button dabaiye 👇",
"buttons": [
"Haan, dikhaiye"
]
},
"4005": {
"body": "Hi {{1}} ji 🎁\n\nWinter aur shaadi season me *gift perfume* sabse zyada pasand hota hai 😍\n\nKiske liye gift chahiye aur budget kitna hai ? 🤔\n\nHum usi hisaab se khaas options bhej denge ✨",
"buttons": [
"Gift ke liye"
]
},
"4006": {
"body": "Namaste {{1}} ji 🙏\n\nAapka order banane me bas ek chhoti si detail chahiye ✨\n\n*Is baar kaunsa naya perfume aur kitni bottle ?* 🤔\n\nBaaki sab hum sambhal lenge 👇",
"buttons": [
"Order banana hai"
]
},
"4007": {
"body": "Hello {{1}} ji 👋\n\nPerfume ki khushboo ya quality dekhni hai ? 🔥\n\nHum real customer ratings aur *nayi* collection ki details bhej dete hain 🤩\n\nKaunsa perfume dekhna chahenge ? 👇",
"buttons": [
"Details bhejiye"
]
},
"4008": {
"body": "Hi {{1}} ji 😍\n\nWinter me kaunsi *nayi* khushboo try karni hai ? ❄️\n\nHum aapke liye *khaas* options ready rakhte hain 🔥\n\nAbhi order bana dein ? 👇",
"buttons": [
"Haan, dikhaiye",
"Baad mein"
]
},
"3393": {
"body": "Hi {{1}} ji 😊\n\nAapke sawal ka jawab mil gaya ? ✅\n\nWinter ke liye koi *naya* perfume bhi dekhna ho to bataiye 👀\n\nButton dabaiye 👇",
"buttons": [
"Naya perfume dekhna"
]
},
"4626": {
"body": "Hi {{1}} ji 😊\n\nAapki request humare paas abhi bhi safe hai ✅\n\nPerfume ya size badalna ho to bataiye, *naya* combo bhi dikha dete hain 🔥\n\nOrder bana dein ? 👇",
"buttons": [
"Perfume badalna hai"
]
},
"3383": {
"body": "Namaste {{1}} ji 🙏\n\nAapne humse baat ki thi, yaad hai ? 😊\n\n*Kaunsa perfume dekh rahe the ?* 👀\n\nNaam bata dijiye, khaas details turant bhej dete hain ✨",
"buttons": [
"Perfume batana hai"
]
},
"3900": {
"body": "Namaste {{1}} ji 🙏\n\nYe dekhiye, hamare kuch *khaas* perfumes ki photo 😍\n\nKaunsa pasand aaya ? 🤔\n\nBataiye, uski details aur price bhej dete hain 🔥",
"buttons": [
"Details chahiye"
]
},
"4135": {
"body": "Hi {{1}} ji 😊\n\nKhushboo pasand batayiye 👃\n\nFresh, sweet ya strong - kaunsi chahiye ? 🤔\n\nHum aapke liye 1-2 *khaas* perfume pick kar dete hain ✨",
"buttons": [
"Pasand batata hoon"
]
},
"4147": {
"body": "Hi {{1}} ji 😍\n\nPehle ek perfume 20 ml me try karna chahenge ? 🔥\n\nWinter ke liye sahi *naya* naam hum suggest kar dete hain ✨\n\nShuru karein ? 👇",
"buttons": [
"20 ml try karunga"
]
},
"3371": {
"body": "Namaste {{1}} ji 🙏\n\nAapka perfume order bas confirm hone ki raah dekh raha hai ⏳\n\nAddress ya payment me koi dikkat ho to bataiye 😊\n\nAbhi order confirm karwa dein ? 👇",
"buttons": [
"Order confirm karo"
]
},
"3389": {
"body": "Namaste {{1}} ji 🙏\n\nBas ek step bacha hai ✨\n\n*Address aur pincode* bhej dijiye 📍\n\nUske baad hum abhi order confirm kar dete hain ✅",
"buttons": [
"Address bhejna hai"
]
},
"3372": {
"body": "Hi {{1}} ji 😊\n\nAapka perfume aapke naam se ready rakha hai 🎁\n\nAddress bhej dein ya *COD* select karein ? 🤔\n\nParcel khol kar dekhiye, phir payment kijiye ✅",
"buttons": [
"COD se bhejiye"
]
},
"3374": {
"body": "Hi {{1}} ji 🙏\n\nOrder me koi dikkat aa rahi hai ? 🤔\n\nBata dijiye, hum seedha solve kar dete hain ✅\n\nPhir abhi order confirm kar dete hain 😊",
"buttons": [
"Baat karni hai"
]
},
"4545": {
"body": "Namaste {{1}} ji 🙏\n\nRate poochne ke liye shukriya 😊\n\n*Rate perfume aur size ke hisaab se alag hota hai* ✨\n\nBas bataiye kaunsa perfume dekh rahe the 👀 - hum khaas rate bhej dete hain 🔥",
"buttons": [
"Perfume ka naam bata"
]
},
"3901": {
"body": "Namaste {{1}} ji 🙏\n\nAapne rate poochha tha - ye dekhiye hamare perfumes ki photo 😍\n\n*Kaunsa pasand aaya ?* 🤔\n\nBataiye, uski kimat turant bhej dete hain ✨",
"buttons": [
"Kimat batao"
]
},
"16878": {
"body": "Hi {{1}} ji 🔥\n\nAakhri baar pooch rahe hain 🙏\n\n{{2}}\n\nYe rate aapke naam lock kar dein ? 🔒\n\nAaj hi haan likhiye, order hum bana denge ✅",
"buttons": [
"Rate lock kar do"
]
},
"10766": {
"body": "Hi {{1}} ji 😳\n\nAapke liye {{2}} ?\n\nKya sach me ? 👀 Haan ji ! 🔥\n\nApna combo chuniye ✨\n\nKaunsi khushboo chahiye - men, women ya unisex ?",
"buttons": [
"Mujhe chahiye"
]
},
"13584": {
"body": "Hi {{1}} ji 👋\n\nEk sawal 🤔\n\n{{2}} - is rate par aapka order bana dein ? 🔥\n\nCOD available hai, parcel khol kar check karke payment kijiye ✅\n\nBas perfumes ke naam bataiye, combo ready ✨",
"buttons": [
"Mera combo banao"
]
},
"16861": {
"body": "Hi {{1}} ji 😳\n\nAapke liye {{2}} ?\n\nKya sach me ? 👀 Haan ji ! 🔥\n\nApni pasand ka combo chuniye ✨\n\nMen, women ya unisex - kaunsi khushboo chahiye ?",
"buttons": [
"Rate pakka karo"
]
},
"16868": {
"body": "Hi {{1}} ji 👋\n\nEk sawal 🤔\n\n{{2}} - is rate par aapka order bana dein ? 🔥\n\nCOD available hai, parcel khol kar check karke payment kijiye ✅\n\nPerfumes ke naam bataiye, abhi order bana dete hain ✨",
"buttons": [
"Combo bana do"
]
},
"16876": {
"body": "Hi {{1}} ji 👋\n\nEk chhota sa sawal 🤔\n\nAapke liye {{2}} - chalega ? 🔥\n\nAaj hi order karenge to dispatch ki taiyari abhi shuru ✅\n\nOrder bana dein ?",
"buttons": [
"Ji haan, bana do"
]
},
"4594": {
"body": "Hello {{1}} ji 🙏\n\nTM Perfume House se bol rahe hain 😊\n\nPichhli baar aapne humse perfume liya tha, shukriya ❤️\n\n*Is baar kaunsi nayi khushboo try karni hai ?* 👀\n\nWinter ka khaas collection ready hai 🔥",
"buttons": [
"Nayi khushboo bataye"
]
},
"3903": {
"body": "Namaste {{1}} ji 🙏\n\nPichhli baar aapne humse perfume liya tha, shukriya ❤️\n\nYe dekhiye hamare *nayi* collection ki photo 😍\n\nIs baar kaunsi khushboo chahiye ? 🤔",
"buttons": [
"Nayi khushboo dekhni"
]
},
"4009": {
"body": "Namaste {{1}} ji 🙏\n\nAapne pehle perfume ke baare me poochha tha 😊\n\nFresh ya sweet - kis khushboo ki family pasand hai ? 🤔\n\nHum aapke liye *khaas* option dhoondh dete hain ✨",
"buttons": [
"Khushboo batana hai"
]
},
"3905": {
"body": "Hi {{1}} ji 😊\n\nAapki perfume request ke liye hamari team ne *khaas* details taiyaar ki hain 👀\n\nDekhna chahenge ? 👇",
"buttons": [
"Details dekhni hain"
]
},
"3906": {
"body": "Namaste {{1}} ji 🙏\n\nAapne hamare perfumes ke baare me poochha tha 😊\n\n*Perfume ka naam ya size* bata dijiye ✨\n\nHum aapke liye khaas jawab bhej dete hain 👇",
"buttons": [
"Naam bata raha hoon"
]
},
"3907": {
"body": "Hi {{1}} ji 😊\n\nAapki perfume enquiry ki details bhejne ke liye bas ek reply chahiye ✨\n\n*Kaunsa perfume pasand hai ?* 🤔\n\nNaam bataiye, khaas details abhi bhej dete hain 👇",
"buttons": [
"Reply kar raha hoon"
]
},
"3909": {
"body": "Hi {{1}} ji 😊\n\nAapne jo perfume dekha tha, uski jaankari bhejni baaki hai 👀\n\n*Naam ya photo* bhej dijiye ✨\n\nHum khaas details abhi bhej dete hain 📸",
"buttons": [
"Photo bhejta hoon"
]
},
"3910": {
"body": "Namaste {{1}} ji 🙏\n\nAapki enquiry ke hisaab se hum *khaas* perfume suggest kar sakte hain 😍\n\nKaisi khushboo pasand hai - fresh, sweet ya woody ? 🤔\n\nWinter combo bhi dikha dete hain 🔥",
"buttons": [
"Khushboo batata hoon"
]
},
"3911": {
"body": "Hi {{1}} ji 😊\n\nAapki perfume request abhi open hai ✅\n\nJaankari ya order ke liye bas reply kijiye 👇\n\nHum khaas options abhi bhej dete hain ✨",
"buttons": [
"Order dena hai"
]
},
"3375": {
"body": "Namaste {{1}} ji 🙏\n\nSize ke baare me poochha tha 🤔\n\n*20 ml, 50 ml ya 100 ml* - kaunsa size lena hai ? 🔥\n\nHum size aur rate ka farak dikha dete hain, abhi order bana dein ? 👇",
"buttons": [
"Size ka farak batao"
]
},
"3366": {
"body": "Hi {{1}} ji 😊\n\nPehli baar le rahe hain to *20 ml* se shuru kijiye ✨\n\nPasand aaye to bada size baad me 😍\n\n20 ml ke naye options dekhna chahenge ? 👇",
"buttons": [
"20 ml ke options"
]
},
"153": {
"body": "Hello 😊\n\nAbhi tak confirmation nahi aaya, koi issue hai ? 🤔\n\nBata dijiye, hum solve kar denge ✅\n\nAaj order confirm karenge to meri taraf se *khaas surprise* bhi rahega 🎁",
"buttons": [
"Ok i want to order"
]
},
"31": {
"body": "🏴‍☠️ Tmperfumehouse ka *naya* milestone ! 🎉\n\n🧴 380+ fragrances\n🏷️ 92+ brands\n⭐ 7,000+ Google reviews\n\nSab aapki wajah se 🙌\n\nKoi perfume jo aap hamesha se chahte the ? 💭\n\nBataiye, hum use *25% oil concentration* me recreate karenge ✨\n\n🎁 Reply karke apni pasand batayiye",
"buttons": [
"I have one in mind",
"Show me crazy offers"
]
},
"386": {
"body": "Hi {{1}} ji 👋\n\nAapki perfume enquiry ke baad aapke liye *khaas* selection ready hai 😍\n\nKya dekhna chahenge ? 🤔\n\nNeeche button dabaiye 👇",
"buttons": [
"Haan, dikhaiye",
"Naya collection"
]
},
"5361": {
"body": "Hi {{1}} 😊\n\nAapka order abhi confirm nahi hua, koi baat nahi 🙏\n\nAapke liye ek *khaas* detail ready hai 👀\n\n*Payment ki details* chahiye ? 🤔\n\nAaj hi confirm karwa dein ? Bas haan likh dijiye 👇",
"buttons": []
},
"401": {
"body": "Hi {{1}} 😊\n\nAapne {{2}} ko humse baat ki thi, yaad hai ? 👀\n\nAapke perfume ka *khaas* selection ready hai ✨\n\nDekhna chahenge ? 👇",
"buttons": [
"Haan, dikhaiye",
"Abhi nahi"
]
},
"398": {
"body": "Hi {{1}} 😊\n\nAapne {{3}} ko {{2}} ke baare me poochha tha 🤔\n\nAbhi bhi chahiye ? Hum *khaas* details bhej dete hain ✨\n\nButton dabaiye 👇",
"buttons": [
"Haan, chahiye",
"Abhi nahi"
]
},
"402": {
"body": "Hi {{1}} 😊\n\nAapka {{2}} aapke area me kitne din me pahunchega, dekhna hai ? 🚚\n\nBas apna *pincode* bhej dijiye 📍\n\nHum turant bata dete hain ✨",
"buttons": [
"Pincode bhejta hoon",
"Abhi nahi"
]
},
"400": {
"body": "Hi {{1}} 😊\n\nAapne {{3}} ko {{2}} ke baare me poochha tha 👀\n\n*Kaunsa size chahiye - 20, 50 ya 100 ml ?* 🤔\n\nSize bataiye, hum khaas details bhej dete hain ✨",
"buttons": [
"Size bata raha hoon",
"Abhi nahi"
]
},
"3193": {
"body": "Hi {{1}} 😊\n\nAapke liye perfumes ka *naya* collection ready hai 🔥\n\nKaunsi khushboo dekhni hai - fresh, sweet ya woody ? 🤔\n\nButton dabaiye 👇",
"buttons": [
"Naya collection",
"Khushboo batana"
]
},
"3085": {
"body": "Hello {{1}} 🌸\n\nAapka perfume kaisa laga ? 😍\n\nWinter ke liye koi *naya* perfume bhi dekhna ho to bataiye ❄️\n\nButton dabaiye 👇",
"buttons": [
"Bahut badhiya",
"Naya dekhna hai"
]
},
"3155": {
"body": "Hi {{1}} 😊\n\nAapke perfume ki khushboo kitni der tak tikti hai ? ✨\n\nBataiye, hum aapke liye *khaas* long-lasting perfume pick karte hain 🔥",
"buttons": [
"Bahut der tak",
"Thodi kam"
]
},
"3069": {
"body": "Hello {{1}} 🌸\n\nAapko hamara perfume kaisa laga ? 😍\n\nEk tap me bataiye, agli baar ke liye *naya* perfume pick karte hain ✨",
"buttons": [
"Bahut badhiya",
"Thoda alag"
]
},
"3068": {
"body": "Hi {{1}} 😊\n\nTM Perfume House se shopping ka experience kaisa raha ? 🌸\n\nEk tap me bataiye - agle *khaas* perfume ke liye hum yaad rakhenge 👇",
"buttons": [
"Bahut badhiya",
"Aur behtar ho sakta"
]
},
"3088": {
"body": "Hi {{1}} 😊\n\nAapko perfume chunne me madad chahiye ? 🤔\n\nWinter ke liye *khaas* khushboo hum suggest kar dete hain ❄️\n\nButton dabaiye 👇",
"buttons": [
"Haan, madad chahiye",
"Abhi nahi"
]
},
"974": {
"body": "Hi {{1}} 🎁\n\nGift ke liye perfume dekh rahe hain ? 😍\n\nShaadi aur winter season me *gift combo* sabse zyada pasand hota hai 🔥\n\nBudget bataiye, hum options bhej dete hain 👇",
"buttons": [
"Yes, a gift",
"Not now"
]
},
"3087": {
"body": "Hi {{1}} 🎁\n\nKisi ko gift dena hai ? 😊\n\nHum aapke liye *khaas* gift perfume pick kar dete hain ✨\n\nButton dabaiye 👇",
"buttons": [
"Gift chahiye",
"Abhi nahi"
]
},
"3194": {
"body": "Hello {{1}} 🎁\n\nShaadi ya winter me gift perfume dena hai ? 🤔\n\nBataiye, hum *khaas* suggestion bhej dete hain 😍",
"buttons": [
"Gift suggest karo",
"Abhi nahi"
]
},
"3083": {
"body": "Hello {{1}} 😊\n\nAapko kaunsa perfume aur kaunsa size chahiye ? 🤔\n\nBata dijiye, hum aapke liye *khaas* option dhoondh dete hain ✨",
"buttons": [
"Naam bata raha hoon",
"Abhi nahi"
]
},
"3084": {
"body": "Hi {{1}} 😊\n\nBottle chunne me madad chahiye ? 🤔\n\nWinter ke liye *naya* perfume bhi dekhna ho to bataiye 🔥\n\nButton dabaiye 👇",
"buttons": [
"Haan, madad chahiye",
"Abhi nahi"
]
},
"5256": {
"body": "Hi {{1}} 😊\n\nAapki pasand ka *khaas* perfume ready hai 👀\n\nKaunsa size dekhna hai - 20, 50 ya 100 ml ? 🤔\n\nButton dabaiye 👇",
"buttons": [
"20-50 ml dikhaiye",
"100 ml dikhaiye"
]
},
"4292": {
"body": "Hi {{1}} 😍\n\nWinter ki *nayi* khushboo ka reminder 🔔\n\nPerfume ya order me madad chahiye ? 🤔\n\nButton dabaiye 👇",
"buttons": [
"I need help",
"Not now"
]
},
"4293": {
"body": "Hello {{1}} 👋\n\nWinter me kaunsa *naya* perfume lena hai ? 🤔\n\nHumse chat kijiye, hum abhi order bana dete hain 🔥",
"buttons": [
"Chat with us",
"Not now"
]
},
"4291": {
"body": "Hello {{1}} 😍\n\nAgla *khaas* perfume kaunsa lena hai ? 🤔\n\nWinter aur shaadi ke liye options ready hain ✨\n\nChunne me madad karein ? 👇",
"buttons": [
"Yes, please",
"Not now"
]
},
"4290": {
"body": "Hi {{1}} 😊\n\nAapke liye winter ka *khaas* perfume ready hai ❄️\n\nKaunsi khushboo chahiye ? 🤔\n\nButton dabaiye 👇",
"buttons": [
"Perfume help",
"Not now"
]
},
"3070": {
"body": "Hi {{1}} 🙏\n\nAapki koi *khaas* request hai ? 🤔\n\nOrder me badlav, delivery ya naya perfume - jo bhi ho, bataiye 😊\n\nButton dabaiye 👇",
"buttons": [
"I have a request",
"No request"
]
},
"3091": {
"body": "Hi {{1}} 😊\n\nAapko order, delivery ya perfume ke baare me kuch poochhna hai ? 🤔\n\nButton dabaiye, hum *khaas* dhyan se jawab denge ✨",
"buttons": [
"Order poochna hai",
"Perfume poochna hai"
]
},
"3071": {
"body": "Hello {{1}} 🙏\n\nReturn, replacement ya invoice - koi *khaas* request ho to bataiye 📩\n\nHum seedha dekhna shuru kar dete hain ✅",
"buttons": [
"Request bhejna hai",
"Abhi nahi"
]
},
"970": {
"body": "Hi {{1}} 🌸\n\nTM Perfume House se pichhli baar perfume lene ke liye shukriya 😍\n\n*Naya perfume dekhna* chahenge ? ✨",
"buttons": [
"Haan, dikhaiye",
"Abhi nahi"
]
},
"3090": {
"body": "Hello {{1}} 😊\n\nAapko order, delivery ya perfume chunne me kuch chahiye ? 🤔\n\nWinter ke liye *khaas* perfume bhi bata dete hain ❄️",
"buttons": [
"Order me madad",
"Perfume chunna hai"
]
},
"3055": {
"body": "Hi {{1}} 🌸\n\nAap TM Perfume House ke *khaas* customer hain 😍\n\nAgla perfume kaunsa lena hai ? 🤔\n\nButton dabaiye 👇",
"buttons": [
"Naya perfume chahiye",
"Abhi nahi"
]
},
"3062": {
"body": "Hi {{1}} 😊\n\nTM Perfume House ke *khaas* customer ke liye ek sawal 🤔\n\nWinter me kaunsi khushboo try karni hai ? ❄️\n\nButton dabaiye 👇",
"buttons": [
"Fresh khushboo",
"Warm khushboo"
]
},
"3089": {
"body": "Hi {{1}} 😊\n\nAapki details humare paas safe hain ✅\n\nAgla *naya* perfume kaunsa dekhna hai ? 🤔\n\nButton dabaiye 👇",
"buttons": [
"Naya dekhna hai",
"Abhi nahi"
]
},
"3056": {
"body": "Hello {{1}} 🌸\n\nTM Perfume House team ka ek chhota sa sawal 🤔\n\nAapko winter ke liye *khaas* perfume chahiye ya order me madad ? 👇",
"buttons": [
"Perfume chahiye",
"Order me madad"
]
},
"3082": {
"body": "Hi {{1}} 😍\n\nAapne TM Perfume House se perfume liya, mubarak ho ! 🎉\n\nKhushboo kaisi lagi ? 🤔\n\nAgla *naya* perfume bhi pick kar dete hain ✨",
"buttons": [
"Bahut badhiya",
"Thodi alag"
]
},
"404": {
"body": "Hello {{1}} 🌸\n\nAapke order {{2}} ({{3}}) ka perfume kaisa lagta hai ? 😍\n\nBataiye, agla *khaas* perfume hum pick kar dete hain ✨",
"buttons": [
"Bahut badhiya",
"Aur behtar chahiye"
]
},
"403": {
"body": "Hi {{1}} 😊\n\nOrder {{2}} ({{3}}) sahi condition me pahuncha ? 📦\n\nBataiye, uske baad *naya* perfume bhi dekhiye 🔥",
"buttons": [
"Haan, sab badhiya",
"Madad chahiye"
]
},
"3066": {
"body": "Hello {{1}} 🌸\n\nOrder {{2}} ({{3}}) ka perfume kaisa laga ? 😍\n\nApna experience batayiye, agla *khaas* perfume hum pick karenge ✨",
"buttons": [
"Bahut badhiya",
"Thoda alag"
]
},
"4301": {
"body": "Hello {{1}} 🌸\n\nOrder {{2}} ({{3}}) ka perfume kaisa laga ? 😍\n\nButton se batayiye, agla *naya* perfume pick karenge ✨",
"buttons": [
"Bahut badhiya",
"Thoda alag"
]
},
"4314": {
"body": "Hello {{1}} 🌸\n\nOrder {{2}} ({{3}}) ka perfume aapko kaisa laga ? 🤔\n\nApna experience button se batayein 👇\n\nAgla *khaas* perfume hum pick karenge ✨",
"buttons": [
"Bahut badhiya",
"Thoda alag"
]
},
"178": {
"body": "Hi {{1}} 😊\n\nAapne {{2}} liya tha, kaisa lag raha hai ? 🌸\n\n{{3}}\n\nPasand aaya to agla perfume bhi pick kar lein ? Winter + shaadi season me *naye* combos ready hain 🎁👇",
"buttons": [],
"force": true
},
"180": {
"body": "Hello {{1}} 🌸\n\n{{2}} ka perfume kaisa laga ? Khushboo kitni der tak tik rahi hai ? 🤔\n\n{{3}}\n\nPasand aaya ho to *combo* me agla perfume sirf ek tap door hai 🔥\n\nHaan order karein ? 👇",
"buttons": [],
"force": true
},
"183": {
"body": "Hi {{1}} 😍\n\nAapke {{2}} ke baad ab agli khushboo kaunsi ? ✨\n\n{{3}}\n\nWinter special *naye* perfumes dikhaun ? 🎁👇",
"buttons": [],
"force": true
},
"207": {
"body": "Hi {{1}} 😊\n\n{{2}} ke saath sab theek hai na ? 🤔\n\n{{3}}\n\nAur agar aap *naya* perfume try karna chahte ho, to apna size bataiye - combo ready karte hain 🔥\n\nOrder bana dein ? 👇",
"buttons": [],
"force": true
},
"208": {
"body": "Hello {{1}} 🌸\n\nAapne {{2}} liya tha - ek *khaas* sawal: agli baar kaunsa size lena hai ? 20, 50 ya 100 ml ? 🤔\n\n{{3}}\n\nHum aapke liye combo set kar dete hain ✨👇",
"buttons": [],
"force": true
},
"209": {
"body": "Hi {{1}} 😍\n\n{{2}} pasand aaya ? Doston ya family ke liye *gift* bhi dekhna hai ? 🎁\n\n{{3}}\n\nShaadi season ke liye khaas options ready hain 💍👇",
"buttons": [],
"force": true
},
"204": {
"body": "Hi {{1}} 🙂\n\nAapke {{2}} ko 3 hafte ho gaye ! ⏳\n\n{{3}}\n\nAb agla perfume *combo* me lein ? Winter ke liye *naye* options ready hain ❄️🔥\n\nOrder bana dein ? 👇",
"buttons": [],
"force": true
},
"205": {
"body": "Hello {{1}} 🌸\n\n{{2}} ki khushboo ab bhi aati hai ? 😍\n\n{{3}}\n\nTo ek aur *khaas* perfume pick karein ? Season ka best combo abhi ready hai 🎁👇",
"buttons": [],
"force": true
},
"206": {
"body": "Hi {{1}} ✨\n\n{{2}} ke baad kya aap *naya* perfume dhoondh rahe ho ? 🤔\n\n{{3}}\n\nBas size bataiye, hum combo bana dete hain 🔥👇",
"buttons": [],
"force": true
}
}
JSON
, true) ?: [];
        return $h;
    }
}

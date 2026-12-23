import os
import httpx
from dotenv import load_dotenv
from fastapi import FastAPI, Request
from fastapi.responses import HTMLResponse

load_dotenv()

TOKEN = os.getenv("MAX_BOT_TOKEN")
MINI_APP_URL = os.getenv("MINI_APP_URL", "https://example.com/app")
MAX_API_URL = "https://platform-api2.max.ru"

app = FastAPI()


# Простейшая страница Mini App (заглушка для проверки)
@app.get("/app", response_class=HTMLResponse)
async def mini_app():
    return """
    <!DOCTYPE html>
    <html lang="ru">
    <head>
      <meta charset="UTF-8">
      <meta name="viewport" content="width=device-width, initial-scale=1.0">
      <title>ФлешКонспект</title>
      <style>
        body { font-family: system-ui, sans-serif; padding: 24px; text-align: center; background: #f5f7fa; }
        .card { background: #fff; padding: 24px; border-radius: 16px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); }
        h1 { margin-top: 0; font-size: 22px; }
        p { color: #555; }
      </style>
    </head>
    <body>
      <div class="card">
        <h1>ФлешКонспект</h1>
        <p>Mini App успешно запущен внутри MAX!</p>
      </div>
    </body>
    </html>
    """


# Функция отправки сообщения в MAX
async def send_welcome(user_id: int):
    if not TOKEN:
        return
    headers = {
        "Authorization": TOKEN,  # в некоторых версиях API нужен формат без Bearer, проверьте в доке dev.max.ru
        "Content-Type": "application/json",
    }
    payload = {
        "text": "Привет! Загружай фото конспекта или слайда лекции, а я соберу из него карточки для запоминания.",
        "attachments": [
            {
                "type": "inline_keyboard",
                "payload": {
                    "buttons": [
                        [
                            {
                                "type": "open_app",
                                "text": "Открыть мини-приложение",
                                "web_app": MINI_APP_URL,
                            }
                        ]
                    ]
                },
            }
        ],
    }
    async with httpx.AsyncClient() as client:
        await client.post(
            f"{MAX_API_URL}/messages",
            params={"user_id": user_id},
            headers=headers,
            json=payload,
            timeout=10,
        )


# Точка входа для вебхука MAX
@app.post("/webhook")
async def webhook(request: Request):
    data = await request.json()
    update_type = data.get("update_type")

    # Ловим старт бота или любое текстовое сообщение
    if update_type in ("bot_started", "message_created"):
        user = (
            data.get("user")
            or data.get("message", {}).get("sender")
            or {}
        )
        user_id = user.get("user_id")
        if user_id:
            await send_welcome(user_id)

    return {"ok": True}
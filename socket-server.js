const crypto = require('crypto');
const express = require('express');
const http = require('http');
const cors = require('cors');
const mysql = require('mysql2/promise');
const { Server } = require('socket.io');

const PORT = Number(process.env.CHAT_SOCKET_PORT || 3001);
const app = express();
app.use(cors({ origin: true, credentials: true }));

const server = http.createServer(app);
const io = new Server(server, {
  cors: { origin: true, credentials: true },
});

const pool = mysql.createPool({
  host: process.env.DB_HOST || 'localhost',
  user: process.env.DB_USER || 'root',
  password: process.env.DB_PASSWORD || 'maharasi@2005',
  database: process.env.DB_NAME || 'roriri_points_project',
  waitForConnections: true,
  connectionLimit: 10,
});

async function verifyToken(token) {
  if (!token || typeof token !== 'string') return null;
  const tokenHash = crypto.createHash('sha256').update(token).digest('hex');
  const [rows] = await pool.execute(
    `SELECT crs.user_id, crs.role, p.name
     FROM chat_realtime_sessions crs
     INNER JOIN person p ON p.id = crs.user_id
     WHERE crs.token_hash = ? AND crs.expires_at > NOW()
     LIMIT 1`,
    [tokenHash],
  );
  return rows[0] || null;
}

async function canJoinRoom(user, room) {
  const [type, idText] = String(room || '').split(':');
  const id = Number(idText);
  if (!Number.isInteger(id) || id <= 0) return false;
  if (user.role === 'admin') return true;

  if (type === 'group') {
    const [rows] = await pool.execute(
      `SELECT id FROM group_members
       WHERE group_id = ? AND user_id = ? AND status = 'active'
       LIMIT 1`,
      [id, user.user_id],
    );
    return rows.length > 0;
  }

  if (type === 'personal') {
    const [rows] = await pool.execute(
      `SELECT id FROM personal_chats
       WHERE id = ? AND employee_id = ? AND status = 'active'
       LIMIT 1`,
      [id, user.user_id],
    );
    return rows.length > 0;
  }

  return false;
}

io.use(async (socket, next) => {
  try {
    const user = await verifyToken(socket.handshake.auth?.token);
    if (!user) return next(new Error('Unauthorized'));
    socket.user = user;
    return next();
  } catch (error) {
    return next(error);
  }
});

io.on('connection', socket => {
  socket.join(`user:${socket.user.user_id}`);
  socket.broadcast.emit('presence:update', {
    userId: socket.user.user_id,
    status: 'online',
  });

  socket.on('room:join', async payload => {
    const room = payload?.room;
    if (await canJoinRoom(socket.user, room)) {
      socket.join(room);
    }
  });

  socket.on('typing', async payload => {
    const room = payload?.room;
    if (await canJoinRoom(socket.user, room)) {
      socket.to(room).emit('typing', {
        room,
        userId: socket.user.user_id,
        name: socket.user.name,
      });
    }
  });

  socket.on('message:new', async payload => {
    const room = payload?.room;
    if (await canJoinRoom(socket.user, room)) {
      socket.to(room).emit('message:new', {
        room,
        message: payload.message,
      });
    }
  });

  socket.on('message:seen', async payload => {
    const room = payload?.room;
    if (await canJoinRoom(socket.user, room)) {
      socket.to(room).emit('message:seen', {
        room,
        userId: socket.user.user_id,
        lastMessageId: payload.lastMessageId,
      });
    }
  });

  socket.on('disconnect', () => {
    socket.broadcast.emit('presence:update', {
      userId: socket.user.user_id,
      status: 'offline',
    });
  });
});

app.get('/health', (_req, res) => {
  res.json({ ok: true });
});

server.listen(PORT, () => {
  console.log(`Chat Socket.io server listening on http://localhost:${PORT}`);
});

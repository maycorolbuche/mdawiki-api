import { createConnection, type Connection, type RowDataPacket } from "mysql2/promise";

export class DatabaseContractError extends Error {}

export async function withDatabase<T>(binding: Hyperdrive, work: (connection: Connection) => Promise<T>) {
  const connection = await createConnection({
    host: binding.host, port: binding.port, user: binding.user,
    password: binding.password, database: binding.database,
    charset: "utf8mb4", dateStrings: true, supportBigNumbers: true,
    disableEval: true, multipleStatements: false,
  });
  try {
    const [columns] = await connection.query<RowDataPacket[]>(`
      SELECT COLUMN_NAME FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pages' AND COLUMN_NAME = 'identifier'`);
    if (columns.length === 0) throw new DatabaseContractError();
    return await work(connection);
  } finally {
    connection.destroy();
  }
}
